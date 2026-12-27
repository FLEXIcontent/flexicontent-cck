<?php
/**
 * A notification is sent only to the subscribers who may see the item, and only when its page is public.
 *
 *   php tests/subscriber-access.php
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

	$db = \Joomla\CMS\Factory::$db = new TestDb(array('content' => 'id INTEGER, access INTEGER, catid INTEGER, state INTEGER, publish_up TEXT, publish_down TEXT', 'flexicontent_items_ext' => 'item_id INTEGER, type_id INTEGER', 'flexicontent_types' => 'id INTEGER, access INTEGER', 'categories' => 'id INTEGER, access INTEGER, lft INTEGER, rgt INTEGER, extension TEXT, published INTEGER'));
	eval('namespace Joomla\CMS\Access; final class Access { public static function getAuthorisedViewLevels($id) { return array(1 => array(1), 2 => array(1, 2), 3 => array(1, 2, 3))[$id]; } }');
	eval('final class Notify {' . method_source('plugins/flexicontent/flexinotify/flexinotify.php', '_filterByAccess') . method_source('plugins/flexicontent/flexinotify/flexinotify.php', '_isItemPublic') . '}');
	$db->pdo->exec("INSERT INTO x_flexicontent_types VALUES (1,1),(2,2)");
	$db->pdo->exec("INSERT INTO x_categories (id,access,lft,rgt,extension) VALUES (10,1,1,6,'com_content'),(11,3,2,5,'com_content'),(12,1,3,4,'com_content'),(13,3,1,9,'com_other')");
	$db->pdo->exec("INSERT INTO x_content (id,access,catid) VALUES (1,1,10),(2,2,10),(3,1,10),(4,1,12)"); $db->pdo->exec("INSERT INTO x_flexicontent_items_ext VALUES (1,1),(2,1),(3,2),(4,1)");
	$who = static function ($id) { return array_map(static function ($u) { return $u->id; }, (new Notify)->_filterByAccess((object) array('id' => $id), array((object) array('id' => 1), (object) array('id' => 2), (object) array('id' => 3)))); };
	$same(array(1, 2, 3), $who(1), 'a public item'); $same(array(2, 3), $who(2), 'the access of the item'); $same(array(2, 3), $who(3), 'the access of its type'); $same(array(3), $who(4), 'the access of a parent category');
	$run = str_replace("\r", '', file_get_contents(dirname(__DIR__) . '/plugins/flexicontent/flexinotify/flexinotify.php'));
	$same(true, strpos($run, '$this->_filterByAccess($item, $subscribers)') < strpos($run, "// Send notifications (optionally"), 'the list is filtered before the mails are sent');

	// The page of the item must be public
	$db->pdo->exec("UPDATE x_categories SET published = 1"); $db->pdo->exec("INSERT INTO x_categories (id,access,lft,rgt,extension,published) VALUES (14,1,10,13,'com_content',0),(15,1,11,12,'com_content',1)");
	$soon = gmdate('Y-m-d H:i:s', time() + 1800); $ago = gmdate('Y-m-d H:i:s', time() - 1800); $zero = '0000-00-00 00:00:00'; $id = 100;
	foreach (array(
		'published' => array(true, 1, 10, null, null), 'in progress' => array(true, -5, 10, $ago, null), 'archived' => array(true, 2, 10, $ago, $soon), 'empty dates' => array(true, 1, 10, $zero, $zero),
		'unpublished' => array(false, 0, 10, $ago, null), 'pending' => array(false, -3, 10, $ago, null), 'draft' => array(false, -4, 10, $ago, null), 'trashed' => array(false, -2, 10, $ago, null),
		'scheduled' => array(false, 1, 10, $soon, null), 'expired' => array(false, 1, 10, $ago, $ago), 'unpublished category' => array(false, 1, 14, $ago, null), 'below an unpublished category' => array(false, 1, 15, $ago, null),
	) as $what => list($public, $state, $cat, $up, $down)) {
		$db->pdo->prepare('INSERT INTO x_content VALUES (?,1,?,?,?,?)')->execute(array(++$id, $cat, $state, $up, $down));
		$same($public, (new Notify)->_isItemPublic((object) array('id' => $id)), 'public: ' . $what);
	}
	$a = strpos($run, 'if (!$this->_isItemPublic($item))');
	$same(true, $a !== false && $a > strpos($run, '$this->sendOwnerNotification($item, $owner, $params)') && $a < strpos($run, '$this->sendNotifications($item, $subscribers, $params)'), 'checked for the subscribers, not for the owner');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
