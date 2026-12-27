<?php
/**
 * The text of a review form is given only to a user who may see the item.
 *
 *   php tests/review-text-access.php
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

	$db = \Joomla\CMS\Factory::$db = new TestDb(array('content' => 'id INTEGER, state INTEGER, access INTEGER, catid INTEGER, publish_up TEXT, publish_down TEXT',
		'flexicontent_items_ext' => 'item_id INTEGER, type_id INTEGER', 'flexicontent_types' => 'id INTEGER, access INTEGER', 'categories' => 'id INTEGER, access INTEGER'));
	eval('final class Security { public static function viewableCategoryQuery($user, $published) { return "SELECT id FROM #__categories WHERE access IN (" . implode(",", $user->levels) . ")"; }' . method_source('site/classes/helpers/security.php', 'canViewReviewedItem') . '}');
	$db->pdo->exec('INSERT INTO x_flexicontent_types VALUES (1,1),(2,3)'); $db->pdo->exec('INSERT INTO x_categories VALUES (1,1),(2,3)');
	$rows = array(1 => '1,1,1,NULL,NULL', 2 => '1,1,1,NULL,NULL', 3 => '0,1,1,NULL,NULL', 4 => '1,3,1,NULL,NULL', 5 => '1,1,2,NULL,NULL', 6 => "1,1,1,'2999-01-01',NULL", 7 => "1,1,1,NULL,'2020-01-01'", 8 => '1,1,1,NULL,NULL');
	foreach ($rows as $id => $row) { $db->pdo->exec("INSERT INTO x_content VALUES ($id,$row)"); $db->pdo->exec("INSERT INTO x_flexicontent_items_ext VALUES ($id," . ($id === 8 ? 2 : 1) . ')'); }
	$seen = static function () use ($user) { return array_values(array_filter(range(1, 9), static function ($id) use ($user) { return Security::canViewReviewedItem($id, $user); })); };
	$same(array(1, 2), $seen(), 'a visitor: published items; not by access of the item, its category or type, nor before or after its dates');
	$user->may = true; $same(array(1, 2, 3, 6, 7), $seen(), 'who may change the state sees the unpublished ones too');
	$text = method_source('site/controller.php', 'getreviewtext');
	$same(array(1, 0), array(substr_count($text, 'flexicontent_security::canViewReviewedItem('), substr_count($text, 'getAuthorisedViewLevels')), 'the task uses the common check');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
