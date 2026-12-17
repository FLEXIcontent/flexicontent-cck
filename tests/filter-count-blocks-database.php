<?php
// Disposable InnoDB fixtures with real triggers. Never use production credentials.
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
foreach (['Absent','Ready','Partial','Wrong','Removed'] as $state)
{
	eval('class Blocks'.$state.' { public static $facetCandidates = [];'.$methods.'}');
}
function checkBlock($ok, $message)
{
	if (!$ok) throw new RuntimeException($message);
}
$p = 'cb'.bin2hex(random_bytes(5)).'_';
$rel = $p.'flexicontent_fields_item_relations';
$blocks = $p.'flexicontent_filter_blocks';
$fields = $p.'flexicontent_fields';
$test = new class($link, $p) {
	public $sql, $onRead;
	public function __construct(public $db, public $prefix) {}
	public function getPrefix() { return $this->prefix; }
	public function quote($s) { return "'".$this->db->real_escape_string($s)."'"; }
	public function setQuery($sql) {
		$this->sql = str_replace('#__', $this->prefix, $sql);
		if ($this->onRead && str_starts_with($sql, 'SELECT field_id, block_id, payload')) ($this->onRead)();
		return $this;
	}
	public function loadResult() { return $this->db->query($this->sql)->fetch_row()[0]; }
	public function loadObjectList($key = null) {
		$data = [];
		$r = $this->db->query($this->sql);
		while ($row = $r->fetch_object()) {
			if ($key === null) $data[] = $row;
			else $data[$row->$key] = $row;
		}
		return $data;
	}
};
$run = function ($suffix) use ($link, $root, $p) {
	$sql = file_get_contents($root.'/admin/installation/filter-count-blocks'.$suffix.'.sql');
	foreach (explode(';', str_replace('#__', $p, $sql)) as $statement)
	{
		if (trim($statement) !== '') $link->query($statement);
	}
};
$link->query("CREATE TABLE $rel (field_id INT, item_id INT, pos INT, value MEDIUMTEXT,
	PRIMARY KEY(field_id,item_id,pos)) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try
{
	$link->query("CREATE TABLE $fields (id INT PRIMARY KEY, field_type VARCHAR(20), isfilter INT) ENGINE=InnoDB");
	$link->query("INSERT INTO $fields VALUES (1,'checkbox',1),(2,'radio',1),(3,'text',1)");
	$link->query('CREATE TEMPORARY TABLE fc_articles (id INT PRIMARY KEY, access_level INT DEFAULT 1, state INT DEFAULT 1,
		lang VARCHAR(5) DEFAULT \'en\', start_day INT DEFAULT 0, end_day INT DEFAULT 99, cat INT DEFAULT 1)');
	for ($i = 0; $i < 10000; $i += 500)
	{
		$link->query('INSERT INTO fc_articles(id) VALUES ('.implode('),(', range($i+1,$i+500)).')');
	}
	$link->query("INSERT INTO $rel SELECT 1,id,1,IF(id%2,'red','blue') FROM fc_articles");
	$link->query("INSERT INTO $rel SELECT 2,id,1,IF(id%3,'0','blue') FROM fc_articles");
	$link->query("INSERT INTO $rel VALUES (1,1,2,'red'),(1,1,3,'blue'),(1,1000,2,'red'),(3,1,1,'other')");
	checkBlock(!BlocksAbsent::facetBlockCollation($test), 'missing migration');
	$run('');
	$run('-refresh');
	checkBlock($test->setQuery("SELECT COUNT(*) FROM $blocks")->loadResult() == 20, 'block population');
	checkBlock(BlocksReady::facetBlockCollation($test)==='utf8mb4_unicode_ci','invalidation rules');
	$keys = [1=>1,2=>2];
	$codes = ['red','blue','0'];
	$head = 'SELECT fi.value AS value, fi.value AS text, COUNT(DISTINCT fi.item_id) as found FROM #__flexicontent_fields_item_relations AS fi ';
	$all = 'WHERE 1 AND (fi.item_id BETWEEN 1 AND 10000)';
	$n = 0;
	$compare = function ($condition, $label) use ($link,$test,$head,$keys,$codes,&$n) {
		$tmp = 'fc_view_iids_'.(++$n);
		$link->query("CREATE TEMPORARY TABLE $tmp (id INT, KEY(id))");
		$link->query("INSERT INTO $tmp SELECT id FROM fc_articles WHERE $condition");
		$link->query("INSERT INTO $tmp SELECT id FROM fc_articles WHERE id = 1 AND $condition");
		$where = "WHERE 1 AND fi.item_id IN(SELECT id FROM $tmp)";
		$compact = BlocksReady::compactFacetScope($test, $where);
		$rows = [];
		checkBlock(BlocksReady::blockFacetCounts($test, $compact, $keys, $codes, $rows), 'unused blocks for '.$label);
		foreach ($keys as $id)
		{
			$expected = $test->setQuery($head.$where.' AND fi.field_id ='.$id.' GROUP BY value')->loadObjectList('value');
			ksort($expected);
			ksort($rows[$id]);
			checkBlock(serialize($rows[$id])===serialize($expected), 'wrong counts for '.$label);
		}
		$link->query("DROP TEMPORARY TABLE $tmp");
	};
	$compare('1','all and duplicates');
	$compare('id BETWEEN 2 AND 9999','both partial edges');
	$compare('id BETWEEN 1001 AND 9000','exact boundaries');
	$link->query("UPDATE fc_articles SET access_level=2 WHERE id=1000");
	$link->query("UPDATE fc_articles SET state=0 WHERE id=1001");
	$link->query("UPDATE fc_articles SET start_day=5 WHERE id=1002");
	$link->query("UPDATE fc_articles SET end_day=5 WHERE id=1003");
	$link->query("UPDATE fc_articles SET lang='fr' WHERE id=1004");
	$link->query("UPDATE fc_articles SET cat=2 WHERE id=1005");
	foreach ([1,2] as $level) foreach ([4,5,6] as $day)
	{
		$compare("access_level <= $level AND state=1 AND start_day <= $day AND end_day >= $day AND lang='en' AND cat=1", "level $level day $day");
	}
	$link->begin_transaction();
	$link->query("INSERT INTO $rel VALUES (1,3501,2,'blue')");
	$compare('1','insert');
	$link->query("UPDATE $rel SET value='red' WHERE field_id=2 AND item_id=3900");
	$compare('1','edit');
	$link->query("DELETE FROM $rel WHERE field_id=1 AND item_id=7000");
	$compare('1','delete');
	$link->query("UPDATE $rel SET field_id=2,item_id=9010,pos=2 WHERE field_id=1 AND item_id=100");
	$compare('1','move across fields and blocks');
	$link->rollback();
	checkBlock($test->setQuery("SELECT COUNT(*) FROM $blocks")->loadResult()==20, 'transactional rollback');
	$compare('1','rollback');
	$rows = [];
	foreach (['WHERE 1',$all.' AND fi.item_id <> 2','WHERE 1 AND (fi.item_id BETWEEN 1 AND 1000)'] as $scope)
	{
		checkBlock(!BlocksReady::blockFacetCounts($test,$scope,$keys,$codes,$rows) && !$rows,'unsupported scope');
	}
	checkBlock(!BlocksReady::blockFacetCounts($test,$all,$keys,[...$codes,'RED'],$rows) && !$rows,'colliding keys');
	$test->onRead = fn() => $link->query("DELETE FROM $rel WHERE field_id=1 AND item_id=1");
	checkBlock(!BlocksReady::blockFacetCounts($test,$all,$keys,$codes,$rows) && !$rows,'change during planning');
	$test->onRead = null;
	$compare('1','missing block');
	$run('-refresh');
	$compare('1','refresh');
	foreach (['Red','red ',null,str_repeat('r',65),'unknown'] as $value)
	{
		$link->begin_transaction();
		$v = $value===null ? 'NULL' : $test->quote($value);
		$link->query("UPDATE $rel SET value=$v WHERE field_id=1 AND item_id=2");
		checkBlock(!BlocksReady::blockFacetCounts($test,$all,$keys,$codes,$rows) && !$rows, 'unknown live value');
		$link->rollback();
	}
	$link->query("UPDATE $blocks SET payload='broken' WHERE field_id=1 AND block_id=2");
	checkBlock(!BlocksReady::blockFacetCounts($test,$all,$keys,$codes,$rows) && !$rows,'bad payload');
	$link->query("DROP TRIGGER {$p}fc_blocks_au");
	checkBlock(!BlocksPartial::facetBlockCollation($test),'missing invalidation');
	$link->query("CREATE TRIGGER {$p}fc_blocks_au AFTER UPDATE ON $rel FOR EACH ROW DELETE FROM $blocks WHERE field_id=OLD.field_id");
	checkBlock(!BlocksWrong::facetBlockCollation($test),'wrong invalidation');
	$run('-remove');
	checkBlock(!BlocksRemoved::facetBlockCollation($test),'removal');
	echo "$n exact scope comparisons per field, visibility, schedules, mutations, concurrency guard and fallback passed on ".$link->server_info."\n";
}
finally
{
	$link->rollback();
	$link->query("DROP TABLE IF EXISTS $rel, $fields, $blocks");
}
