<?php
// Temporary fixtures, including the same article in multiple categories.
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
$conn = $filterTestConnection;
$conn->set_charset('utf8mb4');
$conn->query("SET SESSION sql_mode='STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY'");
$file = file_get_contents(dirname(__DIR__).'/site/classes/flexicontent.fields.php');
$a = strpos($file, 'private static function primeFacetCounts(');
$b = strpos($file, 'static function getFilterValues(', $a);
eval('class VisibleTest { public static $facetCandidates = [];'
	. str_replace('private static function','public static function',substr($file,$a,$b-$a)).'}');
function verifyView($ok, $message)
{
	if (!$ok) throw new RuntimeException($message);
}
$db = new class($conn) {
	public $sql, $fail = false;
	public function __construct(public $link) {}
	public function getVersion() { return $this->link->server_info; }
	public function isMariaDb() { return stripos($this->getVersion(),'MariaDB') !== false; }
	public function setQuery($sql) { $this->sql = str_replace('#__','vt_', $sql); return $this; }
	public function loadObjectList() {
		if ($this->fail) throw new RuntimeException('Unsupported window function');
		$r = $this->link->query($this->sql);
		$data = [];
		while ($row = $r->fetch_object()) $data[] = $row;
		return $data;
	}
};
$conn->query('CREATE TEMPORARY TABLE vt_flexicontent_items_tmp (
	id INT UNSIGNED PRIMARY KEY, type_id INT, catid INT, access INT, state INT, publish_up DATETIME,
	publish_down DATETIME, created_by INT, language VARCHAR(8), featured INT)');
$conn->query('CREATE TEMPORARY TABLE vt_flexicontent_types (id INT PRIMARY KEY, access INT)');
$conn->query('CREATE TEMPORARY TABLE vt_categories (id INT PRIMARY KEY, access INT, published INT)');
$conn->query('CREATE TEMPORARY TABLE vt_flexicontent_cats_item_relations (itemid INT, catid INT, PRIMARY KEY(catid,itemid), KEY(itemid))');
$conn->query('INSERT INTO vt_flexicontent_types VALUES (1,1),(2,2)');
$conn->query('INSERT INTO vt_categories VALUES (1,1,1),(2,2,1),(3,1,0),(4,1,1)');
$join = ' JOIN #__flexicontent_types AS ty ON i.type_id = ty.id JOIN #__flexicontent_cats_item_relations AS rel ON rel.itemid = i.id JOIN #__categories AS c ON c.id = i.catid';
$base = ' WHERE 1';
$n = 0;
$compare = function ($where, $name, $fallback = false) use ($db, $conn, $join, &$n) {
	$expected = $db->setQuery('SELECT DISTINCT i.id FROM #__flexicontent_items_tmp AS i'.$join.$where.' ORDER BY i.id')->loadObjectList();
	$ids = array_map('intval',array_column($expected,'id'));
	$predicate = VisibleTest::directFacetScope($db,$join,$where);
	verifyView(($predicate==='')===$fallback, 'unexpected path for '.$name);
	if ($fallback) return;
	verifyView(str_contains($db->sql,'EXISTS (SELECT 1')===!str_contains($where,'rel.'), 'wrong assignment test for '.$name);
	verifyView(str_contains($db->sql,$where), 'a model predicate was modified');
	if ($db->isMariaDb()) verifyView(!str_contains($db->sql,'NO_JOIN_INDEX'), 'MySQL hint on MariaDB');
	if (!$ids) verifyView($predicate===' AND 1=0','empty scope must stay empty');
	$live = $conn->query('SELECT fi.item_id FROM (SELECT id AS item_id FROM vt_flexicontent_items_tmp) fi WHERE 1'
		.$predicate.' ORDER BY fi.item_id');
	verifyView(array_map('intval',array_column($live->fetch_all(MYSQLI_NUM),0))===$ids, 'ID mismatch for '.$name);
	$n++;
};
$compare($base,'empty');
$values = [];
foreach (range(1,400) as $id) $values[] = "($id,1,1,1,1,NULL,NULL,99,'*',0)";
$conn->query('INSERT INTO vt_flexicontent_items_tmp VALUES '.implode(',',$values));
$conn->query('INSERT INTO vt_flexicontent_cats_item_relations SELECT id,1 FROM vt_flexicontent_items_tmp');
$conn->query('INSERT INTO vt_flexicontent_cats_item_relations SELECT id,2 FROM vt_flexicontent_items_tmp WHERE id%2=0');
$compare($base, 'duplicate memberships');
$compare($base.' AND rel.catid IN (1,2)', 'selected categories');
$compare($base.' AND rel.catid IN (2) AND i.id <= 32', '16 distinct runs');
$compare($base.' AND rel.catid IN (2) AND i.id <= 34', '17 distinct runs',true);
$compare($base.' AND rel.catid IN (2)', 'fragmented',true);
$compare($base.' AND rel.catid IN (99)', 'missing category');
$conn->query('DELETE FROM vt_flexicontent_cats_item_relations WHERE itemid IN (1,40,400)');
$conn->query("UPDATE vt_flexicontent_items_tmp SET
	type_id=CASE id WHEN 2 THEN 2 WHEN 3 THEN 77 ELSE 1 END,
	catid=CASE id WHEN 4 THEN 2 WHEN 5 THEN 3 WHEN 6 THEN 4 WHEN 7 THEN 77 ELSE 1 END,
	access=IF(id=8,2,1),state=CASE id WHEN 9 THEN 0 WHEN 10 THEN -5 WHEN 11 THEN -2 ELSE 1 END,
	publish_up=IF(id=12,'2030-01-01',NULL),publish_down=IF(id=13,'2030-01-01',NULL),
	language=CASE id WHEN 14 THEN 'fr-FR' WHEN 15 THEN 'en-GB' ELSE '*' END,
	featured=IF(id IN (10,14),1,0)");
foreach (['2029-12-31','2030-01-01','2030-01-02'] as $date)
{
	foreach (['1','1,2'] as $levels)
	{
		foreach (['',' OR i.created_by=99'] as $owner)
		{
			$where = $base." AND (i.state IN (1,-5)$owner) AND (i.publish_up IS NULL OR i.publish_up <= '$date'$owner)"
				. " AND (i.publish_down IS NULL OR i.publish_down >= '$date'$owner)"
				. " AND ((c.published=1 AND i.catid NOT IN (4))$owner)"
				. " AND (i .language='*' OR i.language='en-GB') AND ty.access IN ($levels) AND c.access IN ($levels)"
				. " AND i.access IN ($levels) AND i.catid NOT IN (4)";
			$compare($where, 'publication, language and inherited access');
			$compare($where.' AND rel.catid IN (1,2)', 'scoped access');
		}
	}
}
$compare($base.' AND i.state <> -2', 'privileged view');
$compare($base.' AND i.featured=1', 'featured');
$compare($base.' AND i.created_by=99 AND i.id != 8', 'author');
foreach ([' GROUP BY i.id',' HAVING 1',' LIMIT 5',' AND EXISTS (SELECT 1)',' UNION SELECT 1',';'] as $extra)
{
	verifyView(VisibleTest::directFacetScope($db,$join,$base.$extra)==='', 'custom SQL must stay on existing path');
}
verifyView(VisibleTest::directFacetScope($db,$join.' LEFT JOIN extras x ON x.id=i.id',$base)==='', 'unsupported join');
verifyView(VisibleTest::directFacetScope($db,$join,'')==='', 'unrestricted query');
$db->fail = true;
verifyView(VisibleTest::directFacetScope($db,$join,$base)==='', 'statement failure');
echo "$n exact ID comparisons, ownership, state, language, schedules, orphaned rows and fallbacks passed on ".$conn->server_info."\n";
