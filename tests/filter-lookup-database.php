<?php
// CLI only. Temporary tables disappear when the test connection closes.
if (PHP_SAPI !== 'cli') exit;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
if (!isset($filterTestConnection))
{
	$name = getenv('FC_AUTOCOMPLETE_TEST_DATABASE');
	if (!$name) throw new RuntimeException('Set FC_AUTOCOMPLETE_TEST_DATABASE to a disposable database');
	$filterTestConnection = new mysqli(getenv('FC_AUTOCOMPLETE_TEST_HOST') ?: '127.0.0.1',
		getenv('FC_AUTOCOMPLETE_TEST_USER') ?: 'root', getenv('FC_AUTOCOMPLETE_TEST_PASSWORD') ?: '', $name,
		(int) (getenv('FC_AUTOCOMPLETE_TEST_PORT') ?: 3306), getenv('FC_AUTOCOMPLETE_TEST_SOCKET') ?: null);
}
$link = $filterTestConnection;
$link->set_charset('utf8mb4');
$link->query("SET SESSION sql_mode='STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY'");
$root = dirname(__DIR__);
$src = file_get_contents($root.'/site/classes/flexicontent.fields.php');
$a = strpos($src, 'private static function primeFacetCounts(');
$b = strpos($src, 'static function getFilterValues(', $a);
$methods = str_replace('private static function', 'public static function', substr($src, $a, $b-$a));
foreach (['Absent', 'Partial', 'Ready', 'Mismatch', 'WrongIndex', 'Removed'] as $state)
{
	eval('class Lookup'.$state.' { public static $facetCandidates = [];'.$methods.'}');
}
$test = new class($link) {
	public $sql, $fail = false;
	public function __construct(public $connection) {}
	public function quote($s) { return "'".$this->connection->real_escape_string($s)."'"; }
	public function setQuery($sql) {
		$this->sql = str_replace('#__flexicontent_fields_item_relations', 'local_counts', $sql);
		return $this;
	}
	public function loadObjectList($key = null) {
		if ($this->fail && str_contains($this->sql, 'fi.fc_filter_value')) throw new RuntimeException('optional index unavailable');
		$data = [];
		$r = $this->connection->query($this->sql);
		while ($row = $r->fetch_object()) {
			if ($key === null) $data[] = $row;
			else $data[$row->$key] = $row;
		}
		return $data;
	}
};
function checkLookup($ok, $message)
{
	if (!$ok) throw new RuntimeException($message);
}
$link->query("CREATE TEMPORARY TABLE local_counts (
	field_id INT NOT NULL, item_id INT NOT NULL, suborder INT NOT NULL, value MEDIUMTEXT NULL,
	PRIMARY KEY (field_id,item_id,suborder)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$link->query('CREATE TEMPORARY TABLE fc_view_iids_91 (id INT, KEY(id))');
$link->query('INSERT INTO fc_view_iids_91 VALUES (1),(2),(2),(4),(5),(6)');
$long = str_repeat('x',64);
$link->query("INSERT INTO local_counts VALUES
	(1,1,1,'red'), (1,1,2,'red'), (1,1,3,'blue'), (1,2,1,'red'), (1,3,1,'red'), (1,4,1,'0'), (1,6,1,'$long'),
	(2,1,1,'red'), (2,2,1,'Red'), (3,1,1,'blue'), (3,4,1,'blue '),
	(4,2,1,'retired'), (5,1,1,NULL), (6,6,1,'$long!'), (7,3,1,'not-visible'), (8,4,1,'??')");
checkLookup(!LookupAbsent::hasFacetLookup($test), 'no migration');
$migration = str_replace('#__flexicontent_fields_item_relations', 'local_counts',
	file_get_contents($root.'/admin/installation/filter-lookup-index.sql'));
[$column, $index] = explode(';', $migration);
$link->query($column);
checkLookup(!LookupPartial::hasFacetLookup($test), 'column only');
$link->query($index);
checkLookup(LookupReady::hasFacetLookup($test), 'complete index');
checkLookup($link->query('SELECT * FROM local_counts LIMIT 1')->field_count === 4, 'unchanged wildcard projection');
$scope = 'SELECT fi.value AS value, fi.value AS text, COUNT(DISTINCT fi.item_id) as found FROM #__flexicontent_fields_item_relations AS fi WHERE 1 AND fi.item_id IN(SELECT id FROM fc_view_iids_91)';
$tail = ' GROUP BY value ';
$codes = ['red','blue','0',$long];
$keys = array_combine(range(1,8),range(1,8));
$compare = function () use ($test,$scope,$tail,$codes,$keys) {
	$rows = [];
	$ok = LookupReady::indexedFacetCounts($test, 'WHERE 1 AND (fi.item_id BETWEEN 1 AND 2 OR fi.item_id BETWEEN 4 AND 6)', $keys, $codes, $rows);
	checkLookup($ok && array_keys($rows)===[1,7], 'ambiguous, unknown or oversized values require fallback');
	$expected = $test->setQuery($scope.' AND fi.field_id =1'.$tail)->loadObjectList('value');
	ksort($expected);
	ksort($rows[1]);
	checkLookup(serialize($rows[1])===serialize($expected) && !$rows[7], 'distinct visible items and hidden-only field');
	return $rows[1];
};
$original = $compare();
checkLookup($original['red']->found == 2 && $original['0']->found == 1 && $original[$long]->found == 1, 'duplicates, zero and 64 bytes');
$link->begin_transaction();
$link->query("INSERT INTO local_counts VALUES(1,5,1,'blue')");
checkLookup($compare()['blue']->found == 2, 'insert');
$link->query("UPDATE local_counts SET value='blue' WHERE field_id=1 AND item_id=2");
checkLookup($compare()['red']->found == 1, 'update');
$link->query('DELETE FROM local_counts WHERE field_id=1 AND item_id=4');
checkLookup(!isset($compare()['0']), 'delete');
$link->query('UPDATE local_counts SET item_id=3,suborder=2 WHERE field_id=1 AND item_id=5');
checkLookup($compare()['blue']->found == 2, 'move into hidden item');
$link->rollback();
checkLookup($compare()==$original, 'rollback');
LookupReady::$facetCandidates = array_fill(1,8,'same');
$cache = [];
LookupReady::primeFacetCounts($test,$scope,$tail,1,[8=>'active'],$cache,array_fill_keys($codes,true));
checkLookup(str_contains($test->sql,'fi.fc_filter_value') && count($cache)===2, 'combined path');
checkLookup(isset($cache[hash('sha256',$scope.' AND fi.field_id =1'.$tail)]), 'use the original cache key');
$rows = [];
checkLookup(!LookupReady::indexedFacetCounts($test,'WHERE 1',[1=>1],['red'],$rows) && !$rows, 'never use a truncated group');
$test->fail = true;
checkLookup(!LookupReady::indexedFacetCounts($test,'WHERE 1',$keys,$codes,$rows) && !$rows,'statement failure');
$test->fail = false;
$link->query('ALTER TABLE local_counts DROP INDEX fc_filter_lookup');
$link->query('ALTER TABLE local_counts ADD INDEX fc_filter_lookup (field_id,item_id,fc_filter_value)');
checkLookup(!LookupWrongIndex::hasFacetLookup($test), 'wrong key order');
$link->query('ALTER TABLE local_counts DROP INDEX fc_filter_lookup');
$link->query('ALTER TABLE local_counts DROP COLUMN fc_filter_value');
checkLookup(!LookupRemoved::hasFacetLookup($test), 'rollback to original schema');
$link->query(str_replace('VARCHAR(64)', 'VARCHAR(64) COLLATE utf8mb4_bin', $column));
$link->query($index);
checkLookup(!LookupMismatch::hasFacetLookup($test), 'different collation');
echo 'Filter index schema, scope, collisions, live writes and rollback passed on '.$link->server_info."\n";
