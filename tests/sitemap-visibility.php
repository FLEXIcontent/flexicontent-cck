<?php
/**
 * The JSitemap source has only what the visitor can open: no items before their publication date, none of a closed
 * type, and nothing in or below a category that is closed or not published.
 *
 *   php tests/sitemap-visibility.php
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

	define('JPATH_SITE', sys_get_temp_dir() . '/fc-sitemap-' . bin2hex(random_bytes(6)));
	eval('interface JMapFilePlugin {} class JRegistry extends \Joomla\Registry\Registry {} class JMapException extends \Exception {} class JMapModel { public $limitRows = 0; }
		final class FlexicontentHelperRoute { public static function getItemRoute($s) { return "item-$s"; } public static function getCategoryRoute($s) { return "cat-$s"; } }');
	eval('namespace Joomla\CMS\Router; final class Route { public static function _($u) { return $u; } }');
	class JDatabase
	{
		private $db;
		public function __construct($db) { $this->db = $db; }
		public function quoteName($n) { return $n; }
		public function qn($n) { return $n; }
		public function q($t) { return $this->db->quote($t); }
		public function getQuery($new) { return new class { private $p = array('select' => array(), 'from' => array(), 'where' => array()); public function __call($n, $a) { $this->p[$n][] = $a[0]; return $this; }
			public function __toString() { return 'SELECT ' . implode(',', $this->p['select']) . ' FROM ' . $this->p['from'][0] . ' WHERE ' . implode(' AND ', $this->p['where']); } }; }
		public function __call($name, $args) { if ($name === 'setQuery') $args = array(str_replace('ISNULL(', 'is_empty(', $args[0])); $r = $this->db->$name(...$args); return $r === $this->db ? $this : $r; }
	}
	$db = new TestDb(array('content' => 'id INTEGER, alias TEXT, language TEXT, title TEXT, catid INTEGER, modified TEXT, publish_up TEXT, publish_down TEXT, metakey TEXT, state INTEGER, access INTEGER',
		'flexicontent_items_ext' => 'item_id INTEGER, type_id INTEGER', 'flexicontent_types' => 'id INTEGER, published INTEGER, access INTEGER',
		'categories' => 'id INTEGER, parent_id INTEGER, lft INTEGER, rgt INTEGER, alias TEXT, title TEXT, modified_time TEXT, extension TEXT, published INTEGER, access INTEGER, language TEXT'));
	$register = method_exists($db->pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
	$db->pdo->$register('is_empty', static function ($v) { return $v === null ? 1 : 0; });
	// A public, B closed with D below it, C not published with E below it, F below A
	$db->pdo->exec("INSERT INTO x_categories VALUES (2,1,1,4,'a','A','','com_content',1,1,'*'),(3,1,5,8,'b','B','','com_content',1,3,'*'),(4,1,9,12,'c','C','','com_content',0,1,'*'),
		(5,3,6,7,'d','D','','com_content',1,1,'*'),(6,4,10,11,'e','E','','com_content',1,1,'*'),(7,2,2,3,'f','F','','com_content',1,1,'*')");
	// The pages of an unpublished type (3) stay open, only the access level of a type counts
	$db->pdo->exec('INSERT INTO x_flexicontent_types VALUES (1,1,1),(2,1,3),(3,0,1)');
	$db->pdo->exec('INSERT INTO x_flexicontent_items_ext VALUES (1,1),(3,1),(10,1),(11,1),(12,1),(13,2),(14,3)');
	$soon = gmdate('Y-m-d H:i:s', time() + 1800); $ago = gmdate('Y-m-d H:i:s', time() - 1800);
	$items = array(1 => "'$ago',NULL,1,1,2", 2 => "'$soon',NULL,1,1,2", 3 => "NULL,NULL,1,1,2", 4 => "'0000-00-00 00:00:00','0000-00-00 00:00:00',1,1,2", 5 => "'2020-01-01 00:00:00','$ago',1,1,2", 6 => "'2020-01-01 00:00:00','$soon',1,1,2", 7 => "NULL,NULL,1,3,2", 8 => "NULL,NULL,1,1,3", 9 => "NULL,NULL,0,1,2",
		10 => "NULL,NULL,1,1,5", 11 => "NULL,NULL,1,1,6", 12 => "NULL,NULL,1,1,7", 13 => "NULL,NULL,1,1,2", 14 => "NULL,NULL,1,1,2");
	foreach ($items as $id => $row) { list($up, $down, $state, $access, $cat) = str_getcsv($row, ',', "'", ''); $v = static function ($d) { return $d === 'NULL' ? 'NULL' : "'$d'"; }; $db->pdo->exec("INSERT INTO x_content VALUES ($id,'i$id','*','T$id',$cat,'',{$v($up)},{$v($down)},'',$state,$access)"); }
	\Joomla\CMS\Factory::$db = $db;
	$helpers = JPATH_SITE . '/components/com_flexicontent/classes/helpers';
	mkdir($helpers, 0777, true);
	file_put_contents($helpers . '/security.php', '<?php require_once ' . var_export(dirname(__DIR__) . '/site/classes/helpers/security.php', true) . ';');
	$source = static function () use ($db) {
		$data = (new JMapFilePluginFLEXIcontent)->getSourceData(new JRegistry(array()), new JDatabase($db), new JMapModel);
		$ids = array_map(static function ($i) { return (int) $i->id; }, $data['items'] ?? array()); sort($ids);
		$titles = array();
		foreach ($data['categories_tree'] as $parent => $cats) foreach ($cats as $cat) $titles[] = $parent . ':' . $cat->category_title;
		sort($titles);
		return array($ids, $titles);
	};
	try {
		require dirname(__DIR__) . '/plugins/jsitemap/flexicontent/flexicontent.php';
		$guest = $source();
		$user->levels = array(1, 3);
		$member = $source();
		$user->levels = array(9);
		$nobody = $source();
	} finally { unlink($helpers . '/security.php'); foreach (array('/components/com_flexicontent/classes/helpers', '/components/com_flexicontent/classes', '/components/com_flexicontent', '/components', '') as $dir) rmdir(JPATH_SITE . $dir); }
	$same(array(1, 3, 4, 6, 12, 14), $guest[0], 'the items that a visitor may see now');
	$same(array('0:A', '2:F'), $guest[1], 'the categories that a visitor may see');
	$same(array(1, 3, 4, 6, 7, 8, 10, 12, 13, 14), $member[0], 'the items for a user of the level');
	$same(array('0:A', '0:B', '2:F', '3:D'), $member[1], 'the categories for a user of the level');
	$same(array(array(), array()), $nobody, 'nothing for a user without any of the levels');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
