<?php
/**
 * A non-translatable field with several values per row is copied to the translations, together with its search index.
 *
 *   php tests/non-translatable-multiple-values.php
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

	eval('final class ArrayHelper { public static function toInteger($a) { return array_map("intval", (array) $a); } }');
	$db = new TestDb(array(
		'flexicontent_basicsearch_index' => 'item_id INTEGER, field_id INTEGER, search_index TEXT',
		'flexicontent_advsearch_index' => 'item_id INTEGER, field_id INTEGER, extraid INTEGER, search_index TEXT, value_id TEXT',
		'flexicontent_advsearch_index_field_5' => 'item_id INTEGER, field_id INTEGER, extraid INTEGER, search_index TEXT, value_id TEXT',
		'flexicontent_items_ext' => 'item_id INTEGER, search_index TEXT',
	));
	$loop = source_part('admin/models/parentclassitem.php', "\t\t\t\t\t\tif (!empty(\$field->use_suborder) && is_array(\$posted_value))\n\t\t\t\t\t\t{\n\t\t\t\t\t\t\t\$obj->suborder = 1;\n\t\t\t\t\t\t\tforeach", "\t\t\t\t\t\t// ISSET will also skip -null-");
	eval('final class Translated { public $_db;' . method_source('admin/models/parentclassitem.php', 'copySearchIndex') . '
		public function index(...$a) { $this->copySearchIndex(...$a); }
		public function values($field, $posted_value, $assoc_item_ids) { $mval_query = true; $rel_query_vals = array(); $rel_update_objs = array(); $obj = (object) array("field_id" => $field->id, "item_id" => 7, "valueorder" => 2);' . $loop . ' return array($rel_query_vals, count($rel_update_objs)); } }');
	$model = new Translated; $model->_db = $db;

	$field = (object) array('id' => 5, 'use_suborder' => true, 'untranslatable' => 1);
	$same(array(array("(5,7,2,1,'a')", "(5,8,2,1,'a')", "(5,9,2,1,'a')", "(5,7,2,2,'b')", "(5,8,2,2,'b')", "(5,9,2,2,'b')"), 6), $model->values($field, array('a', 'b'), array(8, 9)), 'every value is stored for the item and its translations');
	$field->untranslatable = 0;
	$same(array(array("(5,7,2,1,'a')"), 1), $model->values($field, array('a'), array(8, 9)), 'a translatable field is stored for the item only');

	$db->pdo->exec("INSERT INTO x_flexicontent_basicsearch_index VALUES (7,5,'new'),(7,6,'english'),(8,5,'old'),(8,6,'deutsch')");
	foreach (array('', '_field_5') as $table) $db->pdo->exec("INSERT INTO x_flexicontent_advsearch_index$table VALUES (7,5,0,'new','n'),(7,5,1,'more','m'),(8,5,0,'old','o')");
	$db->pdo->exec("INSERT INTO x_flexicontent_advsearch_index VALUES (8,6,0,'deutsch','d')");
	$db->pdo->exec("INSERT INTO x_flexicontent_items_ext VALUES (7,'x'),(8,'old | deutsch')");
	$model->index(7, array(8), array(5), array(5));
	$same(array('5,new', '6,deutsch'), $db->rows('flexicontent_basicsearch_index WHERE item_id=8', 'field_id,search_index', '1'), 'the text index of the translation');
	$same(array('5,0,n', '5,1,m', '6,0,d'), $db->rows('flexicontent_advsearch_index WHERE item_id=8', 'field_id,extraid,value_id', '1,2'), 'the filter index of the translation');
	$same(array('0,n', '1,m'), $db->rows('flexicontent_advsearch_index_field_5 WHERE item_id=8', 'extraid,value_id', '1'), 'the index table of the field');
	$same(array('7,x', '8,new | deutsch'), $db->rows('flexicontent_items_ext', 'item_id,search_index', '1'), 'the text of the whole translation');

	// Removing the only searchable value must clear the aggregate even without remaining rows.
	$db->pdo->exec("DELETE FROM x_flexicontent_basicsearch_index WHERE field_id=5");
	foreach (array('', '_field_5') as $table) $db->pdo->exec("DELETE FROM x_flexicontent_advsearch_index$table WHERE item_id=7");
	$db->pdo->exec("INSERT INTO x_flexicontent_items_ext VALUES (9,'obsolete')");
	$db->pdo->exec("INSERT INTO x_flexicontent_basicsearch_index VALUES (9,5,'obsolete')");
	$model->index(7, array(8, 9), array(5), array(5));
	$same(array('7,x', '8,deutsch', '9,'), $db->rows('flexicontent_items_ext', 'item_id,search_index', '1'), 'empty and nonempty translated text');
	$same(array('8,6'), $db->rows('flexicontent_advsearch_index', 'item_id,field_id', '1'), 'only local filters remain');
	$same(array(), $db->rows('flexicontent_advsearch_index_field_5', 'item_id', '1'), 'no obsolete per-field filters');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
