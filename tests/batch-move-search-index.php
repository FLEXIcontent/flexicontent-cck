<?php
/**
 * A batch change of categories or tags updates the search and filter index of these fields, and leaves the other fields alone.
 *
 *   php tests/batch-move-search-index.php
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

	/** Doubles of the few Joomla classes that the methods use */
	eval('namespace Joomla\CMS; final class Factory { public static $app; public static $db; public static function getApplication() { return self::$app; }
		public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; } public static function getDate() { return new class { public function toSql() { return gmdate("Y-m-d H:i:s"); } }; } }');
	eval('namespace Joomla\CMS\Language; final class Text { public static function _($t) { return $t; } public static function sprintf($t, ...$a) { return $t . " " . implode(" ", $a); } }');
	eval('namespace Joomla\Registry; class Registry { public $v; public function __construct($v = array()) { $this->v = is_string($v) ? (array) json_decode($v, true) : (array) $v; } public function get($n, $d = null) { return $this->v[$n] ?? $d; } }');
	final class TestUser { public $id = 5; public $levels = array(1); public $may = false; public function get($n) { return $this->$n; } public function authorise($a, $b = null) { return $this->may; } public function getAuthorisedViewLevels() { return $this->levels; } }
	final class TestApp { public $user; public $messages = array(); public $state = array(); public $input = array();
		public function getIdentity() { return $this->user; } public function enqueueMessage($m, $t = '') { $this->messages[] = $t; }
		public function getUserState($k, $d = null) { return $this->state[$k] ?? $d; } public function setUserState($k, $v) { $this->state[$k] = $v; }
		public function getInput() { return $this; } public function getInt($n, $d = 0) { return (int) ($this->input[$n] ?? $d); } public function getLanguage() { return $this; } public function getTag() { return 'en-GB'; } }
	\Joomla\CMS\Factory::$app = $app = new TestApp; $app->user = $user = new TestUser;

	$db = \Joomla\CMS\Factory::$db = new TestDb(array(
		'content' => 'id INTEGER, language TEXT',
		'flexicontent_basicsearch_index' => 'item_id INTEGER, field_id INTEGER, search_index TEXT',
		'flexicontent_advsearch_index' => 'field_id INTEGER, item_id INTEGER, extraid INTEGER, search_index TEXT, value_id TEXT',
		'flexicontent_advsearch_index_field_13' => 'field_id INTEGER, item_id INTEGER, extraid INTEGER, search_index TEXT, value_id TEXT',
		'flexicontent_items_ext' => 'item_id INTEGER, search_index TEXT',
	));
	$db->pdo->exec("INSERT INTO x_content VALUES (7,'*'),(8,'*'),(9,'*')");
	$db->pdo->exec("INSERT INTO x_flexicontent_basicsearch_index VALUES (7,5,'word'),(7,13,'old cat'),(7,14,'old tag'),(9,13,'other')");
	$db->pdo->exec("INSERT INTO x_flexicontent_advsearch_index VALUES (5,7,0,'word','w'),(13,7,0,'old cat','2'),(14,7,0,'old tag','1'),(13,9,0,'other','2')");
	$db->pdo->exec("INSERT INTO x_flexicontent_advsearch_index_field_13 VALUES (13,7,0,'old cat','2'),(13,9,0,'other','2')");
	$db->pdo->exec("INSERT INTO x_flexicontent_items_ext VALUES (7,'word | old cat | old tag'),(8,''),(9,'other')");
	eval('final class ArrayHelper { public static function toInteger($a) { return array_map("intval", (array) $a); } }
		final class FlexicontentFields { public static function getSearchFields($k, $indexer, $a, $b, $c, $d, $type) { $f = array(); foreach (array(5 => 0, 13 => 1, 14 => 1) as $id => $core) if ($type !== "filter" || $id === 13) $f[$id] = (object) array("id" => $id, "iscore" => $core, "attribs" => "{}"); return $f; } }
		final class FLEXIUtilities { public static function call_FC_Field_Func($type, $method, $args) { $f = $args[0]; if (!$f->iscore) throw new \RuntimeException("a custom field is indexed"); $f->ai_query_vals = array(); $f->search = array();
			if ($f->id === 13) foreach ($f->query_itemids as $i) { $f->ai_query_vals[] = "(13,$i,0,\'new cat\',\'8\')"; $f->search[$i] = "new cat"; } } }
		final class BatchMove { public $_db; public $cparams;' . method_source('admin/models/items.php', 'reindexCoreFields') . ' public function run($ids) { $this->reindexCoreFields($ids); } }');
	$model = new BatchMove; $model->_db = $db; $model->cparams = new \Joomla\Registry\Registry(array());
	$model->run(array(7, '8', 7));
	$same(array('7,5,w', '7,13,8', '8,13,8', '9,13,2'), $db->rows('flexicontent_advsearch_index', 'item_id,field_id,value_id', '1,2'), 'filter index: new category, the removed tag is gone, the custom field stays');
	$same(array('7,8', '8,8', '9,2'), $db->rows('flexicontent_advsearch_index_field_13', 'item_id,value_id', '1'), 'the index table of the field');
	$same(array('7,5,word', '7,13,new cat', '8,13,new cat', '9,13,other'), $db->rows('flexicontent_basicsearch_index', 'item_id,field_id,search_index', '1,2'), 'text index');
	$same(array('7,word | new cat', '8,new cat', '9,other'), $db->rows('flexicontent_items_ext', 'item_id,search_index', '1'), 'the text of the whole item');
	$move = method_source('admin/models/items.php', 'moveitem');
	$same(true, strpos($move, '$this->reindexCoreFields($reindex);') > strpos($move, 'propagateCategoriesToAssocs('), 'the batch move calls it after all categories are stored');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
