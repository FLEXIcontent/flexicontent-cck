<?php
/**
 * The requests of the comments and of the reviews: which items they accept (in progress, archived), the form token of a new
 * session, long names of guests, and an error of the database.
 * Runs the real classes against real tables (SQLite), no bootstrap.
 *
 *   php tests/discussion-requests.php
 */
namespace Joomla\CMS {
	final class Factory
	{
		public static $app, $db;
		public static function getApplication() { return self::$app; }
		public static function getContainer() { return new class { public function get($service) { return Factory::$db; } }; }
		public static function getDate($when = 'now') { return new class { public function toSql() { return '2026-12-24 10:00:00'; } }; }
	}
}
namespace Joomla\CMS\Session {
	final class Session
	{
		public static function getFormToken() { return str_repeat('a', 32); }
		public static function checkToken($method = 'post') { throw new \LogicException('redirects the visitor of a new session'); }
	}
}
namespace Joomla\CMS\Log {
	final class Log { const WARNING = 4; public static $messages = array(); public static function add($m, $p = 0, $c = '') { self::$messages[] = $m; } }
}
namespace Joomla\CMS\Language {
	final class Text
	{
		public static function _($key) { return $key; }
		public static function sprintf($key, ...$args) { return $key . '(' . implode(',', $args) . ')'; }
		public static function plural($key, $n) { return $key; }
	}
}
namespace Joomla\CMS\HTML { final class HTMLHelper { public static function _(...$args) { return ''; } } }
namespace Joomla\CMS\Uri { final class Uri { public static function root($pathonly = false) { return ''; } } }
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
	use Joomla\Registry\Registry;
	use Joomla\CMS\Log\Log;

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
		// As the real one: the limit counts bytes
		public static function dataFilter($value, $max, $type, $check) { $value = strip_tags((string) $value); return $max ? substr($value, 0, $max) : $value; }
	}
	final class UserDouble
	{
		public $name = 'User', $email = 'u@x.test';
		public function __construct(public $id, private $editor = false) {}
		public function getAuthorisedViewLevels() { return array(1); }
		public function getAuthorisedGroups() { return array(1); }
		public function authorise($action, $asset) { return $this->editor; }
	}
	final class Input
	{
		public $server;
		public function __construct(private $data, $server = array()) { $this->server = $server === null ? null : new Input($server, null); }
		public function get($key, $default = null, $filter = '') { return $this->data[$key] ?? $default; }
	}

	$checks = 0; $failures = array();
	function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }

	Factory::$db  = $db = new Db;
	Factory::$app = $app = new class
	{
		public $user;
		public $tmp;
		public function __construct()
		{
			// The limits of the comments of guests are counted in files
			$this->tmp = sys_get_temp_dir() . '/fc-discussion-requests-' . bin2hex(random_bytes(6));
			mkdir($this->tmp);
			register_shutdown_function(function () { array_map('unlink', glob($this->tmp . '/*')); rmdir($this->tmp); });
		}
		public function get($name, $default = null) { return array('tmp_path' => $this->tmp, 'secret' => 'test')[$name] ?? $default; }
		public function getIdentity() { return $this->user; }
		public function getLanguage() { return new class { public function getTag() { return 'en-GB'; } }; }
	};

	require JPATH_ROOT . '/site/classes/helpers/security.php';
	require JPATH_ROOT . '/admin/helpers/discussion/renderer.php';


	/* *** The items *** */

	$db->exec('CREATE TABLE x_content (id INTEGER, catid INTEGER, access INTEGER, state INTEGER, publish_up TEXT, publish_down TEXT)');
	$db->exec('CREATE TABLE x_flexicontent_items_ext (item_id INTEGER, type_id INTEGER)');
	$db->exec('CREATE TABLE x_flexicontent_types (id INTEGER, access INTEGER)');
	$db->exec('CREATE TABLE x_categories (id INTEGER, extension TEXT, lft INTEGER, rgt INTEGER, published INTEGER, access INTEGER)');
	$db->exec('INSERT INTO x_flexicontent_types VALUES (1, 1)');
	$db->exec("INSERT INTO x_categories VALUES (3, 'com_content', 1, 2, 1, 1)");
	// Published, in progress, archived, unpublished, trashed, pending, expired, in progress but not yet started
	$items = array(1 => array(1), 2 => array(-5), 3 => array(2), 4 => array(0), 5 => array(-2), 6 => array(-3), 7 => array(1, null, '2020-01-01 00:00:00'), 8 => array(-5, '2090-01-01 00:00:00'));

	foreach ($items as $id => $item)
	{
		$db->exec("INSERT INTO x_content VALUES ($id, 3, 1, $item[0], " . (empty($item[1]) ? 'NULL' : "'$item[1]'") . ', ' . (empty($item[2]) ? 'NULL' : "'$item[2]'") . ')');
		$db->exec("INSERT INTO x_flexicontent_items_ext VALUES ($id, 1)");
	}

	$allowed = function ($user, $reading) use ($items) {
		return array_values(array_filter(array_keys($items), function ($id) use ($user, $reading) { return flexicontent_security::canViewReviewedItem($id, $user, $reading); }));
	};
	$guest = new UserDouble(0);

	check($allowed($guest, false) === array(1, 2), 'writing: published items and items in progress: ' . json_encode($allowed($guest, false)));
	check($allowed($guest, true) === array(1, 2, 3), 'reading: archived items too: ' . json_encode($allowed($guest, true)));
	check($allowed(new UserDouble(5, true), false) === array_keys($items), 'an editor: every item');

	$plugin = file_get_contents(JPATH_ROOT . '/plugins/flexicontent_fields/discussion/discussion.php');
	check(strpos($plugin, 'canViewReviewedItem((int) $item->id, $user, !$write)') !== false, 'the comments are read of archived items, not written');


	/* *** The box of an archived item *** */

	$params = array('dc_submit_by' => 1, 'dc_likes' => 2, 'dc_reactions' => 2);
	$field  = (object) array('id' => 7, 'label' => 'Comments', 'parameters' => new Registry($params));
	$box    = function ($state, $user, $by = 1) use ($app, $field) {
		$app->user = $user;
		$field->parameters->set('dc_submit_by', $by);
		$renderer = new FlexicontentDiscussionRenderer($field, (object) array('id' => 1, 'title' => 'Item', 'language' => 'en-GB', 'created_by' => 3, 'state' => $state));
		$ctx = $renderer->context();
		$ctx->subscribe = 0;
		return array($ctx->can_post, $ctx->can_vote, $ctx->can_react, $renderer->form() !== '');
	};

	check($box(1, $guest) === array(true, true, true, true), 'a published item: the form, likes and reactions');
	check($box(2, $guest) === array(false, false, false, false), 'an archived item: no form, no likes, no reactions');
	check($box(2, $guest, 2) === array(false, false, false, false), 'an archived item: the visitor is not asked to log in');
	check($box(2, new UserDouble(5, true)) === array(true, true, true, true), 'an archived item: its editor can write');


	/* *** The next threads: the page names the ones that it has *** */

	$db->exec("CREATE TABLE IF NOT EXISTS x_flexicontent_comments (id INTEGER PRIMARY KEY, field_id INTEGER, content_id INTEGER, parent_id INTEGER, user_id INTEGER, state INTEGER, approved INTEGER, likes INTEGER DEFAULT 0, dislikes INTEGER DEFAULT 0, submit_date TEXT, language TEXT DEFAULT '', name TEXT DEFAULT '', email TEXT DEFAULT '', text TEXT DEFAULT '')");
	$db->exec('CREATE TABLE IF NOT EXISTS x_users (id INTEGER PRIMARY KEY, name TEXT, username TEXT)');
	$thread = function ($id) use ($db) { $db->insert('flexicontent_comments', array('id' => $id, 'field_id' => 77, 'content_id' => 1, 'parent_id' => 0, 'user_id' => 0, 'state' => 1, 'approved' => 1, 'submit_date' => sprintf('2026-12-01 10:00:%02d', $id))); };
	foreach (range(1, 9) as $id) $thread($id);
	$app->user = new UserDouble(0);
	$list = (object) array('id' => 77, 'parameters' => new Registry(array('dc_sort' => 'newest')));
	$next = function ($known, $sort = '') use ($list) {
		$rows = FlexicontentDiscussion::getNextThreads($list, array(1), $known, 3, $sort, '', $more);
		return implode(' ', array_map(function ($row) { return $row->id; }, $rows)) . ($more ? ' +' : '');
	};
	check(($got = $next(array(9, 8, 7))) === '6 5 4 +', 'the next page: ' . $got);
	check(($got = $next(array(9, 8, 7, 6, 5, 4))) === '3 2 1', 'the last page: ' . $got);
	check(($got = $next(range(1, 9))) === '', 'nothing left: ' . $got);
	$db->exec('UPDATE x_flexicontent_comments SET state = -2 WHERE id = 8');
	check(($got = $next(array(9, 8, 7))) === '6 5 4 +', 'another moderator removed a thread: the next one is not skipped: ' . $got);
	foreach (array(10, 11, 12) as $id) $thread($id);
	check(($got = $next(array(9, 8, 7))) === '6 5 4 +', 'threads that were written later are not put below the older ones: ' . $got);
	check(($got = $next(array(1, 2, 3), 'oldest')) === '4 5 6 +', 'the oldest first: ' . $got);
	$db->exec('UPDATE x_flexicontent_comments SET likes = 5 WHERE id = 2');
	check(($got = $next(array(12, 11, 10), 'popular')) === '2 9 7 +', 'a thread that moved up by votes is not lost: ' . $got);


	/* *** The token *** */

	$token = str_repeat('a', 32);
	check(flexicontent_security::hasFormToken(new Input(array($token => '1'))), 'the token as a parameter');
	check(flexicontent_security::hasFormToken(new Input(array(), array('HTTP_X_CSRF_TOKEN' => $token))), 'the token as a header');
	check(!flexicontent_security::hasFormToken(new Input(array(str_repeat('b', 32) => '1'), array('HTTP_X_CSRF_TOKEN' => str_repeat('b', 32)))), 'the token of another session');
	check(!flexicontent_security::hasFormToken(new Input(array($token => ''))), 'the token without a value');
	check(!flexicontent_security::hasFormToken(new Input(array())), 'no token');

	$review = preg_match('~private function checkReviewToken\(\)(.*?)\n\t\}~s', file_get_contents(JPATH_ROOT . '/site/controller.php'), $m) ? $m[1] : '';
	check(strpos($review, 'hasFormToken($this->input)') !== false && strpos($plugin, 'hasFormToken($input)') !== false, 'the reviews and the comments use it');


	/* *** Saving *** */

	#[\AllowDynamicProperties]
	class Record { public $id; }
	final class TestDiscussion extends FlexicontentDiscussion
	{
		public static $saved, $error;
		public static function table()
		{
			return new class extends Record
			{
				public function reset() {}
				public function check() { return true; }
				public function getError() { return ''; }
				public function store()
				{
					if (TestDiscussion::$error === 'exception') throw new \RuntimeException('Data too long for column x_secret');
					if (TestDiscussion::$error) return false;
					TestDiscussion::$saved = clone $this;
					$this->id = 1;
					return true;
				}
			};
		}
		public static function getComment($id) { return null; }
	}

	$post = function ($name) use ($field, $guest) {
		$errors = array();
		$field->parameters->set('dc_submit_by', 1);
		$field->parameters->set('dc_guest_email', 0);
		TestDiscussion::$saved = null;
		TestDiscussion::post($field, (object) array('id' => 1, 'title' => 'Item', 'language' => 'en-GB', 'created_by' => 3, 'state' => 1), $guest,
			array('text' => 'Hello', 'name' => $name), $errors);
		return array(TestDiscussion::$saved ? TestDiscussion::$saved->name : null, $errors);
	};

	check($post('Anna') === array('Anna', array()), 'a name');
	check($post(str_repeat('陳', 100)) === array(str_repeat('陳', 100), array()), 'a name of 100 Chinese characters is kept');
	check($post(str_repeat('陳', 130)) === array(str_repeat('陳', 100), array()), 'a longer name is cut after 100 characters');
	check($post('<b> </b>') === array(null, array('FLEXI_DC_ERR_NAME')), 'an empty name');

	foreach (array('exception', 'false') as $kind)
	{
		TestDiscussion::$error = $kind;
		Log::$messages = array();
		check($post('Anna') === array(null, array('FLEXI_DC_ERR_REQUEST')) && count(Log::$messages) === 1, "an error of the database ($kind): a plain message, the details are logged");
	}


	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "discussion-requests: $checks checks passed\n";
}
