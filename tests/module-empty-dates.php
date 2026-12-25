<?php
/**
 * mod_flexicontent, date scope with "null / empty dates": a date column is never compared with an empty text (MySQL 8 stops
 * with error 1525), and items without a date are still listed. Runs the real date scope code, the conditions on SQLite.
 *
 *   php tests/module-empty-dates.php
 */
define('_JEXEC', 1);
require dirname(__DIR__) . '/modules/mod_flexicontent/classes/datetime.php';
final class FLEXIUtilities { public static function isSqlValidDate($date) { return true; } }

$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/modules/mod_flexicontent/helper.php'));
$part   = function ($from, $to) use ($source) {
	$start = strpos($source, $from);
	$end   = $start === false ? false : strpos($source, $to, $start);
	if ($end === false) throw new RuntimeException("$from not found");
	return substr($source, $start, $end - $start);
};
$code = $part("\t\t// Set date comparators\n", "\t\t// custom field scope\n") . $part("\t\tif (!\$behaviour_dates && \$method_dates === 1)\n", "\t\t/**\n\t\t * EXTRA joins for special cases");

$db = new class extends PDO {
	public function __construct() { parent::__construct('sqlite::memory:'); $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
	#[\ReturnTypeWillChange]
	public function quote($value, $type = 2) { return parent::quote((string) $value); }
};
$where = function (array $options) use ($db, $code) {
	extract($options);
	$where = '';
	$method_dates = 3; $date_compare = 0; $isflexi_itemview = false;
	$cdate = '2026-01-01 00:00:00'; $nullDate = '0000-00-00 00:00:00';
	eval($code);
	return $where;
};

$db->exec('CREATE TABLE items (id INTEGER, created TEXT, modified TEXT, publish_up TEXT, publish_down TEXT, value TEXT)');

foreach (array(1 => null, 2 => '2030-01-01 00:00:00', 3 => '2040-01-01 00:00:00', 4 => '0000-00-00 00:00:00', 5 => '') as $id => $date)
{
	// a date column cannot hold an empty text, the value of a field can
	$column = $id === 5 ? null : $date;
	$db->prepare('INSERT INTO items VALUES (?, ?, ?, ?, ?, ?)')->execute(array($id, $column, $column, $column, $column, $date));
}

$failures = array(); $checks = 0;

foreach (array(0 => 'i.created', 1 => 'i.modified', 2 => 'i.publish_up', 4 => 'i.publish_down', 3 => 'dfrel.value') as $date_type => $column)
{
	foreach (array(
		'static start'  => array(array('behaviour_dates' => 0, 'bdate' => '2035-01-01', 'edate' => ''), array(3)),
		'static end'    => array(array('behaviour_dates' => 0, 'bdate' => '', 'edate' => '2035-01-01'), array(2, 4)),
		'dynamic start' => array(array('behaviour_dates' => 1, 'bdate' => '9Y', 'edate' => ''), array(3)),
		'dynamic end'   => array(array('behaviour_dates' => 1, 'bdate' => '', 'edate' => '9Y'), array(2, 4)),
	) as $case => list($options, $dated))
	{
		foreach (array(0, 1) as $nulldates)
		{
			$sql = $where($options + array('date_type' => $date_type, 'nulldates' => $nulldates));
			$checks++;

			if ($date_type !== 3 && preg_match('~=\s*(""|\'\')~', $sql)) $failures[] = "$case, $column: compares a date column with an empty text";

			$ids = $db->query('SELECT id FROM (SELECT * FROM items) AS i WHERE 1' . str_replace(array('dfrel.value', '""'), array('i.value', "''"), $sql) . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
			$ids = array_map('intval', $ids);

			// The empty text sorts before every date, as in MySQL
			$expected = $date_type === 3 && $dated === array(2, 4) ? array(2, 4, 5) : $dated;
			// A zero date counts as empty for a date column; the value of a field is empty when it is an empty text
			if ($nulldates) $expected = array_values(array_unique(array_merge($expected, $date_type === 3 ? array(1, 5) : array(1, 4, 5))));
			sort($expected);
			if ($ids !== $expected) $failures[] = "$case, $column" . ($nulldates ? ' with empty dates' : '') . ': items ' . json_encode($ids) . ', expected ' . json_encode($expected);
		}
	}
}

if ($failures)
{
	fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
	exit(1);
}

echo "module-empty-dates: $checks cases passed\n";
