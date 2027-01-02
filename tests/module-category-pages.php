<?php
/**
 * Run with php tests/module-category-pages.php (PDO SQLite).
 * Exercise the real ranking query and field batching without booting Joomla.
 */
define('_JEXEC', 1);
require dirname(__DIR__) . '/modules/mod_flexicontent/helper.php';

final class FlexicontentFields
{
	public static $calls = 0;

	public static function getFields(&$items, $view, $params)
	{
		if ($view !== 'module' || $params !== null) throw new RuntimeException('Unexpected field rendering');
		self::$calls++;
		foreach ($items as $item) $item->fieldvalues = [$item->id];
	}
}

$db = new class extends PDO {
	public $calls = 0;
	public $sql;

	public function __construct()
	{
		parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}

	public function setQuery($sql)
	{
		$this->sql = $sql;
		$this->calls++;
		return $this;
	}

	public function loadObjectList()
	{
		return $this->query($this->sql)->fetchAll(PDO::FETCH_OBJ);
	}
};
$db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, published INTEGER, catid INTEGER);
	CREATE TABLE categories (id INTEGER PRIMARY KEY, published INTEGER);
	CREATE TABLE assignments (itemid INTEGER, catid INTEGER, ordering INTEGER);
	INSERT INTO items VALUES (1,1,10),(2,1,10),(3,1,20),(4,1,50),(5,0,10),(6,1,20);
	INSERT INTO categories VALUES (10,1),(20,1),(30,1),(40,0),(50,1);
	INSERT INTO assignments VALUES (1,10,1),(2,10,1),(3,10,2),(3,10,2),(5,10,0),
		(3,20,1),(1,20,2),(6,20,3),(4,40,0),(4,50,0);');

$from = ' FROM items AS i JOIN assignments AS rel ON rel.itemid = i.id'
	. ' JOIN categories AS c ON c.id = rel.catid WHERE i.published = 1 AND ';
$order = modFlexicontentHelper::stableOrderBy(' ORDER BY rel.ordering');
$groups = [20, 30, 10, 40];
$condition = new ReflectionMethod(modFlexicontentHelper::class, 'categoryCondition');
$pages = new ReflectionMethod(modFlexicontentHelper::class, 'categoryPageIds');
$fields = new ReflectionMethod(modFlexicontentHelper::class, 'loadCategoryFields');
if (PHP_VERSION_ID < 80100)
{
	$condition->setAccessible(true);
	$pages->setAccessible(true);
	$fields->setAccessible(true);
}

// Keep the original per-category queries where ranking is unavailable or slower.
$ranking = new ReflectionMethod(modFlexicontentHelper::class, 'useCategoryRanking');
if (PHP_VERSION_ID < 80100) $ranking->setAccessible(true);
if ($ranking->invoke(null, new stdClass)) throw new RuntimeException('Unknown driver enabled ranking');
$driver = new class {
	public $maria;
	public $version;
	public function isMariaDb() { return $this->maria; }
	public function getVersion() { return $this->version; }
};
foreach ([
	[false, '5.7.44', false], [false, '8.0.0', true], [false, '9.7.4', true],
	[true, '10.1.48-MariaDB', false], [true, '10.2.1-MariaDB', true], [true, '10.11.19-MariaDB', true],
	[true, '11.0.2-MariaDB', false], [true, '11.4.14-MariaDB', false], [true, '11.8.9-MariaDB', false],
	[true, '13.0.2-MariaDB', false],
] as [$driver->maria, $driver->version, $expected])
{
	if ($ranking->invoke(null, $driver) !== $expected) throw new RuntimeException('Wrong query path for ' . $driver->version);
}

// Item 1 is second in category 20 but belongs primarily to 10. With a limit of
// two, main-only selection must return item 6 in its place, including at offset one.
$assignments = [20 => [3, 1, 6], 30 => [], 10 => [1, 2, 3], 40 => []];
$main = [20 => [3, 6], 30 => [], 10 => [1, 2], 40 => []];
if ($condition->invoke(null, false, true) !== $condition->invoke(null, false, false))
{
	throw new RuntimeException('Main category only affected a single combined list');
}
foreach ([$assignments, $main] as $mainOnly => $all)
{
	$queryFrom = $from . $condition->invoke(null, true, $mainOnly) . ' __CID_WHERE__';
	$uniqueFrom = str_replace('JOIN assignments AS rel', 'JOIN (SELECT DISTINCT * FROM assignments) AS rel', $queryFrom);
	foreach ([[0, 2], [1, 1], [2, 2], [5, 2], [0, 0], [7, 0]] as [$offset, $limit])
	{
		foreach ([true, false] as $show)
		{
			if (!$show && !$limit) continue; // getItems exits before querying in this case.
			$totals = $show ? [90 => 5] : null;
			$db->calls = 0;
			$ids = $pages->invokeArgs(null, [$db, $groups, $queryFrom, $order, $offset, $limit, &$totals]);
			$expected = array_map(static function ($items) use ($offset, $limit) {
				return array_slice($items, $offset, $limit);
			}, $all);
			if ($ids !== $expected || $db->calls !== 1) throw new RuntimeException("Wrong page at $offset, limit $limit");
			if ($totals !== ($show ? [90 => 5] + array_map('count', $all) : null)) throw new RuntimeException('Wrong totals');
			if (!$show && strpos($db->sql, 'COUNT(') !== false) throw new RuntimeException('Unrequested count');
			if (strpos($db->sql, 'GROUP BY') === false) throw new RuntimeException('A repeated row was not grouped');

			// Assignments are unique in the real table. Without another join the list needs no grouping.
			$totals = $show ? [90 => 5] : null;
			$ids = $pages->invokeArgs(null, [$db, $groups, $uniqueFrom, $order, $offset, $limit, &$totals, false]);
			if ($ids !== $expected || $totals !== ($show ? [90 => 5] + array_map('count', $all) : null)) throw new RuntimeException("Wrong ungrouped page at $offset, limit $limit");
			if (strpos($db->sql, 'GROUP BY') !== false) throw new RuntimeException('Unneeded grouping');
		}
	}
}

$a = (object) ['id' => 1];
$b = (object) ['id' => 2];
if (!$fields->invoke(null, [20 => [$a], 30 => [], 10 => [$b]]) || $a->fieldvalues !== [1] || $b->fieldvalues !== [2])
{
	throw new RuntimeException('The original rows did not receive field values');
}
$many = array_map(static function ($id) { return (object) ['id' => $id]; }, range(2, 501));
foreach ([[[$a]], [[], []], [[$a], [clone $a]], [[$a], [(object) ['id' => 3, 'version_id' => 7]]], [[$a], $many]] as $fallback)
{
	if ($fields->invoke(null, $fallback)) throw new RuntimeException('Expected separate field loads');
}
if (FlexicontentFields::$calls !== 1) throw new RuntimeException('Unexpected field batch');
echo "Module category pages and field loads passed\n";
