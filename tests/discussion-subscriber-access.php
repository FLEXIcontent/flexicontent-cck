<?php
/**
 * The subscribers that are told about a comment: the author of the answered comment comes first and is never cut, and nobody
 * is told who cannot open the item or see the field (any more).
 * Runs the real classes against real tables (SQLite), no bootstrap.
 *
 *   php tests/discussion-subscriber-access.php
 */
namespace Joomla\CMS {
	final class Factory
	{
		public static $app, $db, $users = array();
		public static function getApplication() { return self::$app; }
		public static function getContainer()
		{
			return new class {
				public function get($service)
				{
					return $service !== 'Joomla\CMS\User\UserFactoryInterface' ? Factory::$db : new class {
						// As in Joomla: an account that does not exist gives a guest
						public function loadUserById($id) { return Factory::$users[$id] ?? Factory::$users[0]; }
					};
				}
			};
		}
		public static function getDate($when = 'now') { return new class { public function toSql() { return '2026-12-24 10:00:00'; } }; }
	}
}
namespace Joomla\CMS\Log {
	final class Log { const WARNING = 4; public static $messages = array(); public static function add($m, $p = 0, $c = '') { self::$messages[] = $m; } }
}
namespace Joomla\CMS\Language {
	final class Text { public static function _($key) { return $key; } }
}
namespace Joomla\CMS\Uri {
	final class Uri { public static function root($pathonly = false) { return 'https://x.test/'; } }
}
namespace Joomla\Registry {
	final class Registry
	{
		public $data;
		public function __construct($data = array()) { $this->data = (array) $data; }
		public function get($key, $default = null) { return $this->data[$key] ?? $default; }
		public function set($key, $value) { $this->data[$key] = $value; }
	}
}
namespace Joomla\Database { interface DatabaseInterface {} }
namespace {
	use Joomla\CMS\Factory;
	use Joomla\CMS\Log\Log;
	use Joomla\Registry\Registry;

	define('_JEXEC', 1);
	define('JPATH_ROOT', dirname(__DIR__));
	define('JPATH_SITE', JPATH_ROOT);
	define('JPATH_ADMINISTRATOR', JPATH_ROOT . '/admin-does-not-exist');

	/** The queries run against real tables (SQLite) */
	final class Query
	{
		private $parts = array('select' => array(), 'from' => array(), 'where' => array(), 'group' => array(), 'order' => array());
		public function __call($name, $args)
		{
			$name = array('innerJoin' => 'JOIN', 'leftJoin' => 'LEFT JOIN')[$name] ?? $name;

			if ($name === 'join' || $name === 'JOIN' || $name === 'LEFT JOIN')
			{
				$this->parts['from'][] = ($name === 'join' ? strtoupper($args[0]) . ' JOIN ' . $args[1] : $name . ' ' . $args[0]);
				return $this;
			}

			$this->parts[$name] = array_merge($this->parts[$name], (array) $args[0]);
			return $this;
		}
		public function __toString()
		{
			$sql = 'SELECT ' . implode(', ', $this->parts['select']) . ' FROM ' . implode(' ', $this->parts['from']);
			$sql .= $this->parts['where'] ? ' WHERE ' . implode(' AND ', $this->parts['where']) : '';
			$sql .= $this->parts['group'] ? ' GROUP BY ' . implode(', ', $this->parts['group']) : '';
			return $sql . ($this->parts['order'] ? ' ORDER BY ' . implode(', ', $this->parts['order']) : '');
		}
	}
	final class Db extends PDO
	{
		private $sql;
		public $log = array();
		public function __construct() { parent::__construct('sqlite::memory:'); $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
		public function getQuery($new = false) { return new Query; }
		public function getNullDate() { return '0000-00-00 00:00:00'; }
		#[\ReturnTypeWillChange]
		public function quote($value, $type = 2) { return parent::quote((string) $value); }
		public function setQuery($sql, $offset = 0, $limit = 0)
		{
			$this->sql   = str_replace('#__', 'x_', (string) $sql) . ($limit ? ' LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset : '');
			$this->log[] = $this->sql;
			return $this;
		}
		public function execute() { $this->exec($this->sql); return true; }
		public function loadObjectList($key = '')
		{
			$rows = $this->query($this->sql)->fetchAll(PDO::FETCH_OBJ);
			return $key === '' ? $rows : array_column($rows, null, $key);
		}
		public function loadAssocList($key, $column) { return array_column($this->loadObjectList(), $column, $key); }
		public function loadObject() { return $this->loadObjectList()[0] ?? null; }
		public function loadColumn() { return array_map('current', array_map('get_object_vars', $this->loadObjectList())); }
		public function loadResult() { return $this->loadColumn()[0] ?? null; }
		public function insert($table, array $row)
		{
			$this->exec("INSERT INTO x_$table (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_map(array($this, 'quote'), $row)) . ')');
		}
	}
	class flexicontent_html
	{
		public static function getReviewItemGroups($ids, $field) { return array_combine($ids, array_map(function ($id) { return array($id => 'en-GB'); }, $ids)); }
	}
	final class UserDouble
	{
		public function __construct(public $id, private $levels = array(1), public $block = 0, private $editor = false) {}
		public function getAuthorisedViewLevels() { return $this->levels; }
		public function authorise($action, $asset) { return $this->editor && $action === 'core.edit.state'; }
	}

	$checks = 0; $failures = array();
	function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }

	Factory::$db  = $db = new Db;
	Factory::$app = new class
	{
		public function getIdentity() { return Factory::$users[0]; }
		public function getLanguage() { return new class { public function load(...$a) { return true; } public function getTag() { return 'en-GB'; } }; }
		public function get($key, $default = null) { return $default; }
	};

	$db->exec('CREATE TABLE x_flexicontent_comments_subscriptions (id INTEGER PRIMARY KEY, field_id INTEGER DEFAULT 7, content_id INTEGER DEFAULT 42, user_id INTEGER DEFAULT 0, email TEXT, token TEXT, confirmed INTEGER DEFAULT 1)');
	$db->exec("CREATE TABLE x_flexicontent_comments (id INTEGER PRIMARY KEY, field_id INTEGER DEFAULT 7, content_id INTEGER DEFAULT 42, parent_id INTEGER DEFAULT 0, user_id INTEGER DEFAULT 0, name TEXT DEFAULT '', email TEXT DEFAULT '', text TEXT DEFAULT '')");
	$db->exec('CREATE TABLE x_users (id INTEGER PRIMARY KEY, name TEXT, username TEXT)');
	$db->exec('CREATE TABLE x_content (id INTEGER, catid INTEGER, access INTEGER, state INTEGER, publish_up TEXT, publish_down TEXT)');
	$db->exec('CREATE TABLE x_flexicontent_items_ext (item_id INTEGER, type_id INTEGER)');
	$db->exec('CREATE TABLE x_flexicontent_types (id INTEGER, access INTEGER)');
	$db->exec('CREATE TABLE x_categories (id INTEGER, extension TEXT, lft INTEGER, rgt INTEGER, published INTEGER, access INTEGER)');
	$db->exec('INSERT INTO x_content VALUES (42, 3, 1, 1, NULL, NULL)');
	$db->exec('INSERT INTO x_flexicontent_items_ext VALUES (42, 1)');
	$db->exec('INSERT INTO x_flexicontent_types VALUES (1, 1)');
	$db->exec("INSERT INTO x_categories VALUES (3, 'com_content', 1, 2, 1, 1)");

	require JPATH_ROOT . '/site/classes/helpers/security.php';
	require JPATH_ROOT . '/admin/helpers/discussion/discussion.php';
	require JPATH_ROOT . '/admin/helpers/discussion/notifier.php';

	final class TestNotifier extends FlexicontentDiscussionNotifier
	{
		public static $sent = array();
		protected static function mailAvailable() { return true; }
		protected static function getItemUrl($item) { return 'https://x.test/item'; }
		protected static function formatDate($value) { return $value; }
		public static function getCommentConditionContext($comment, $item, $user, $field_id, $questions) { return array(); }
		protected static function sendMail($type, $email, array $data, $language, array $context) { static::$sent[$email] = $type; return true; }
	}

	$subscribe = function ($email, $user_id = 0) use ($db) { $db->insert('flexicontent_comments_subscriptions', array('email' => $email, 'user_id' => $user_id, 'token' => md5($email))); };


	/* *** More subscribers than the limit: the author of the answered comment is told *** */

	for ($i = 1; $i <= 120; $i++) $subscribe('s' . $i . '@x.test');
	$subscribe('last@x.test');
	$subscribe('account@x.test', 9);

	$comment = (object) array('id' => 500, 'field_id' => 7, 'user_id' => 0, 'email' => 'writer@x.test');
	$first   = function ($parent) use ($comment) {
		$rows = FlexicontentDiscussionSubscriptions::recipients($comment, array(42), $parent);
		return array($rows[0]->email, $rows[1]->email, count($rows));
	};

	check($first((object) array('user_id' => 0, 'email' => 'Last@x.test')) === array('last@x.test', 's1@x.test', 100), 'the guest that is answered comes first');
	check($first((object) array('user_id' => 9, 'email' => 'old@x.test')) === array('account@x.test', 's1@x.test', 100), 'the account that is answered comes first');
	check(Log::$messages === array_fill(0, 2, 'FLEXIcontent comment 500: only the first 100 subscribers were told'), 'the cut list is logged');
	Log::$messages = array();
	check($first(null) === array('s1@x.test', 's2@x.test', 100), 'a new comment: in the order of the subscriptions');

	Log::$messages = array();
	$db->exec('DELETE FROM x_flexicontent_comments_subscriptions WHERE id > 100');
	check(count(FlexicontentDiscussionSubscriptions::recipients($comment, array(42))) === 100 && !Log::$messages, 'exactly the limit: all are told, nothing is logged');

	// The ones that are not allowed do not take a place
	$db->exec('DELETE FROM x_flexicontent_comments_subscriptions');
	for ($i = 1; $i <= 150; $i++) $subscribe('b' . $i . '@x.test', $i > 100 ? 0 : 1000 + $i);
	$rows = FlexicontentDiscussionSubscriptions::recipients($comment, array(42), null, function ($row) { return !$row->user_id; });
	check(count($rows) === 50 && $rows[0]->email === 'b101@x.test' && !Log::$messages, 'subscribers without access do not use up the limit');


	// However many are left out, and an address that is refused for one subscription can have another one
	$db->exec('DELETE FROM x_flexicontent_comments_subscriptions');
	$db->exec('BEGIN');
	for ($i = 1; $i <= 2500; $i++) $subscribe('no' . $i . '@x.test', 1000 + $i);
	$subscribe('no7@x.test');
	$subscribe('no7@x.test');
	$subscribe('late@x.test');
	$db->exec('COMMIT');
	$rows = FlexicontentDiscussionSubscriptions::recipients($comment, array(42), null, function ($row) { return !$row->user_id; });
	check(array_column($rows, 'email') === array('no7@x.test', 'late@x.test') && !Log::$messages, 'more than 1000 subscribers without access do not hide the others, an address is told once');


	/* *** Access to the item and to the field *** */

	Factory::$users = array(0 => new UserDouble(0), 11 => new UserDouble(11, array(1, 2)), 12 => new UserDouble(12, array(1, 2), 1), 14 => new UserDouble(14, array(1, 2), 0, true));
	$comment = (object) array('id' => 501, 'field_id' => 7, 'content_id' => 42, 'parent_id' => 0, 'user_id' => 0, 'email' => 'writer@x.test', 'name' => 'W', 'author_name' => 'W',
		'text' => 'Hi', 'language' => 'en-GB', 'state' => 1, 'approved' => 1, 'is_official' => 0, 'submit_date' => '2026-12-24 10:00:00');

	// Every case is an own item: the decision is remembered in a request
	$told = function ($id, $access, $state = 1, $field_access = 1, $cat_published = 1) use ($db, $subscribe, $comment) {
		$db->exec('DELETE FROM x_flexicontent_comments_subscriptions');
		$db->exec("UPDATE x_content SET id = $id, access = $access, state = $state");
		$db->exec("UPDATE x_flexicontent_items_ext SET item_id = $id");
		$db->exec("UPDATE x_categories SET published = $cat_published");
		foreach (array('guest' => 0, 'registered' => 11, 'blocked' => 12, 'removed' => 13, 'editor' => 14) as $name => $user_id) $subscribe($name . '@x.test', $user_id);
		$db->exec("UPDATE x_flexicontent_comments_subscriptions SET content_id = $id");
		$comment = clone $comment;
		$comment->content_id = $id;
		TestNotifier::$sent = array();
		TestNotifier::notifySubscribers($comment, (object) array('id' => 7, 'label' => 'Comments', 'access' => $field_access, 'parameters' => new Registry(array('dc_subscribe' => 1))),
			(object) array('id' => $id, 'title' => 'Item', 'language' => 'en-GB', 'type_id' => 1, 'catid' => 3, 'state' => $state, 'created_by' => 1));
		return implode(' ', array_map(function ($email) { return strstr($email, '@', true); }, array_keys(TestNotifier::$sent)));
	};

	check(($got = $told(43, 1)) === 'guest registered editor', 'a public item: not the blocked and the removed account: ' . $got);
	check(($got = $told(44, 2)) === 'registered editor', 'an item for registered users: not the guest: ' . $got);
	check(($got = $told(45, 3)) === '', 'an item that is not for them any more: nobody: ' . $got);
	check(($got = $told(46, 1, 1, 2)) === 'registered editor', 'a field for registered users: not the guest: ' . $got);
	check(($got = $told(47, 1, 0)) === 'editor', 'an unpublished item: only who can edit it: ' . $got);
	check(($got = $told(48, 1, 1, 1, 0)) === 'editor', 'an unpublished category: only who can edit the item: ' . $got);
	check(!Log::$messages, 'no errors: ' . implode(' | ', Log::$messages));


	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "discussion-subscriber-access: $checks checks passed\n";
}
