<?php
/**
 * Saving an item keeps the values of its unpublished fields, and removes live values only after the new version is stored.
 *
 *   php tests/unpublished-field-values.php
 */
namespace {
	error_reporting(E_ALL);
	set_error_handler(static function ($no, $text, $file, $line) { if (error_reporting() & $no) throw new \ErrorException($text, 0, $no, $file, $line); });
	define('_JEXEC', 1);
	defined('DS') || define('DS', DIRECTORY_SEPARATOR);

	/** The source of a method of the component, with its comments */
	function method_source($file, $name)
	{
		$code = str_replace("\r", '', file_get_contents(dirname(__DIR__) . '/' . $file));
		if (!preg_match('/^([ \t]+)(?:[a-z]+ )*function ' . $name . '\(.*?^\1\}$/ms', $code, $m)) throw new \RuntimeException("Missing $name() in $file");
		return $m[0];
	}
	/** A part of the source, from one text up to another one */
	function source_part($file, $from, $to)
	{
		$code = str_replace("\r", '', file_get_contents(dirname(__DIR__) . '/' . $file));
		$a = strpos($code, $from);
		$b = $a === false ? false : strpos($code, $to, $a + strlen($from));
		if ($b === false) throw new \RuntimeException("Missing in $file: $from");
		return substr($code, $a, $b - $a);
	}
	$failed = 0; $count = 0;
	$same = static function ($expected, $actual, $what) use (&$failed, &$count) {
		$count++;
		if ($expected === $actual) return;
		$failed++;
		echo 'FAILED: ' . $what . "\n  expected " . json_encode($expected) . "\n  found    " . json_encode($actual) . "\n";
	};

	/** The queries run against real tables (SQLite) */
	final class TestDb
	{
		public $pdo; public $log = array(); private $sql;
		public function __construct(array $tables)
		{
			$this->pdo = class_exists('Pdo\Sqlite')
				? new \Pdo\Sqlite('sqlite::memory:')
				: new \PDO('sqlite::memory:');
			$this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
			$register = method_exists($this->pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
			$this->pdo->$register('UTC_TIMESTAMP', static function () { return gmdate('Y-m-d H:i:s'); });
			foreach ($tables as $name => $columns) $this->pdo->exec("CREATE TABLE x_$name ($columns)");
		}
		public function setQuery($sql) { $this->sql = $this->log[] = str_replace(array('#__', 'INSERT IGNORE'), array('x_', 'INSERT OR IGNORE'), (string) $sql); return $this; }
		public function execute() { $this->pdo->exec($this->sql); return true; }
		public function loadColumn() { return $this->pdo->query($this->sql)->fetchAll(\PDO::FETCH_COLUMN); }
		public function loadResult() { return $this->loadColumn()[0] ?? null; }
		public function loadAssocList($key = null) { $rows = $this->pdo->query($this->sql)->fetchAll(\PDO::FETCH_ASSOC); return $key ? array_column($rows, null, $key) : $rows; }
		public function loadObjectList($key = '') { $rows = array_map(static function ($row) { return (object) $row; }, $this->loadAssocList()); return $key ? array_column($rows, null, $key) : $rows; }
		public function quote($text) { return $this->pdo->quote((string) $text); }
		public function getNullDate() { return '0000-00-00 00:00:00'; }
		/** All rows of a table as "a,b,c" */
		public function rows($table, $columns, $order) { return array_map(static function ($r) { return implode(',', $r); }, $this->pdo->query("SELECT $columns FROM x_$table ORDER BY $order")->fetchAll(\PDO::FETCH_NUM)); }
	}

	$db = new TestDb(array(
		'flexicontent_fields' => 'id INTEGER, published INTEGER, iscore INTEGER',
		'flexicontent_fields_item_relations' => 'field_id INTEGER, item_id INTEGER, valueorder INTEGER, suborder INTEGER, value TEXT',
		'flexicontent_items_versions' => 'field_id INTEGER, item_id INTEGER, valueorder INTEGER, suborder INTEGER, version INTEGER, value TEXT, PRIMARY KEY (version, field_id, item_id, valueorder, suborder)',
	));
	$db->pdo->exec("INSERT INTO x_flexicontent_fields VALUES (1,1,0),(2,0,0),(3,-2,0),(4,1,0)");
	$db->pdo->exec("INSERT INTO x_flexicontent_fields_item_relations VALUES (1,7,1,1,'old'),(2,7,1,1,'unpublished'),(3,7,1,1,'trashed'),(1,8,1,1,'other item'),(4,9,1,1,'translation')");

	$class = 'final class SaveOrder { public $_db;
		public function run($item, $data, $last_version, $record_versioned_data, $ver_query_vals, $fields, $assoc_item_ids) { $mval_query = true; $ver_query_vals = $ver_query_vals;
			' . source_part('admin/models/parentclassitem.php', "\t\t\tif (count(\$ver_query_vals))\n", "\t\t\t/**\n\t\t\t * Insert values in item fields relation table") . ' } }';
	eval($class);
	$save = new SaveOrder; $save->_db = $db;
	$item = (object) array('id' => 7);
	$fields = array((object) array('id' => 1, 'iscore' => 0, 'untranslatable' => 0), (object) array('id' => 4, 'iscore' => 0, 'untranslatable' => 1));

	$save->run($item, array('vstate' => 1), 1, true, array("(1,7,1,1,2,'pending')"), $fields, array(9));
	$same(array('1,7,old', '1,8,other item', '2,7,unpublished', '3,7,trashed', '4,9,translation'), $db->rows('flexicontent_fields_item_relations', 'field_id,item_id,value', '1,2'), 'a version that waits for approval changes no live value');
	$same(array('1,2,pending', '2,2,unpublished', '3,2,trashed'), $db->rows('flexicontent_items_versions', 'field_id,version,value', '1'), 'the version has the values of the unpublished fields');

	$save->run($item, array('vstate' => 2), 2, true, array("(1,7,1,1,3,'new')"), $fields, array(9));
	$same(array('1,8,other item', '2,7,unpublished', '3,7,trashed'), $db->rows('flexicontent_fields_item_relations', 'field_id,item_id,value', '1,2'), 'an approved version replaces the values of the published fields only');

	$db->pdo->exec("INSERT INTO x_flexicontent_fields_item_relations VALUES (1,7,1,1,'live')");
	try { $save->run($item, array('vstate' => 2), 3, true, array('(broken'), $fields, array()); $error = false; } catch (\PDOException $e) { $error = true; }
	$same(array(true, '1,7,live'), array($error, $db->rows('flexicontent_fields_item_relations', 'field_id,item_id,value', '1,2')[0]), 'the live values stay if the version cannot be stored');

	$source = str_replace("\r", '', file_get_contents(dirname(__DIR__) . '/admin/models/parentclassitem.php'));
	$same(1, substr_count($source, "'DELETE FROM #__flexicontent_fields_item_relations WHERE item_id = ' . (int) \$item->id\n"), 'the live values are deleted at one place');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
