<?php
/**
 * The replies of comments that are hidden or removed: they are not counted, the state icon of the comments list trashes them
 * with their comment, and removing the imported comments keeps the replies that were written on the site.
 * Runs the real classes against real tables (SQLite), no bootstrap.
 *
 *   php tests/discussion-hidden-replies.php
 */
namespace Joomla\CMS {
	final class Factory
	{
		public static $app, $db;
		public static function getApplication() { return self::$app; }
		public static function getContainer() { return new class { public function get($service) { return Factory::$db; } }; }
	}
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
	use Joomla\Registry\Registry;

	define('_JEXEC', 1);
	define('JPATH_ROOT', dirname(__DIR__));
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
	class FlexicontentModelDiscussionParent
	{
		public $states = array();
		public function setitemstate($id, $state = 1, $cleanCache = true) { $this->states[] = array($id, $state); return true; }
	}

	$checks = 0; $failures = array();
	function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }

	Factory::$db = $db = new Db;
	$user        = new class
	{
		public $id = 0, $moderator = false;
		public function authorise($action, $asset) { return $this->moderator; }
	};
	Factory::$app = new class($user)
	{
		public function __construct(private $user) {}
		public function getIdentity() { return $this->user; }
	};

	$db->exec("CREATE TABLE x_flexicontent_comments (id INTEGER PRIMARY KEY, field_id INTEGER DEFAULT 7, content_id INTEGER, parent_id INTEGER DEFAULT 0,"
		. " thread_id INTEGER DEFAULT 0, depth INTEGER DEFAULT 0, user_id INTEGER DEFAULT 0, language TEXT DEFAULT 'en-GB', state INTEGER DEFAULT 1,"
		. " approved INTEGER DEFAULT 1, import_source TEXT DEFAULT '')");

	foreach (array('votes', 'reactions', 'translations') as $table)
	{
		$db->exec("CREATE TABLE x_flexicontent_comments_$table (comment_id INTEGER)");
	}

	$add = function ($id, $content, $parent = 0, array $more = array()) use ($db) {
		$db->insert('flexicontent_comments', array('id' => $id, 'content_id' => $content, 'parent_id' => $parent) + $more);
	};

	require JPATH_ROOT . '/admin/helpers/discussion/discussion.php';
	require JPATH_ROOT . '/admin/helpers/discussion/importjcomment.php';

	$D     = 'FlexicontentDiscussion';
	$field = function ($id) {
		return (object) array('id' => $id, 'parameters' => new Registry);
	};


	/* *** Counting. The numbers are remembered for a field, every case has an own one *** */

	// Item 1: nothing hidden. Item 2: a trashed comment (10) with 2 replies, and a comment with a reply
	$add(1, 1); $add(2, 1, 1); $add(3, 1, 2);
	$add(10, 2, 0, array('state' => -2)); $add(11, 2, 10); $add(12, 2, 11); $add(13, 2); $add(14, 2, 13);
	// Item 3: the hidden comment is in the middle (31), its reply has a lower id than itself. Item 4: a loop and a hidden comment
	$add(30, 3); $add(29, 3, 31); $add(31, 3, 30, array('approved' => 0)); $add(32, 3, 30);
	$add(40, 4, 41); $add(41, 4, 40); $add(42, 4); $add(43, 4, 0, array('state' => 0));
	// Item 5: everything is hidden
	$add(50, 5, 0, array('state' => -2));

	$db->log = array();
	check($D::counts($field(7), array(1), 'en-GB') === array(1 => 3), 'nothing hidden: all the comments');
	check(count($db->log) === 1, 'nothing hidden: one query, the comments are not read');

	$db->log = array();
	check($D::counts($field(7), array(1, 2, 3, 4, 5, 6), 'en-GB') === array(1 => 3, 2 => 2, 3 => 2, 4 => 1, 5 => 0, 6 => 0), 'the replies of hidden comments are not counted');
	check(count($db->log) === 2, 'the items of a list take two queries at most');
	check(strpos(end($db->log), 'IN (2,3,4)') !== false, 'the comments are read only for the items with hidden and visible ones');

	// A moderator sees the comment that waits for approval, and then its reply
	$db->exec('UPDATE x_flexicontent_comments SET field_id = 8 WHERE content_id = 3');
	$user->id = 5;
	$user->moderator = true;
	check($D::counts($field(8), array(3), 'en-GB') === array(3 => 4), 'a moderator: the comment that waits and its reply are counted');


	/* *** The state icon of the comments list *** */

	$source = file_get_contents(JPATH_ROOT . '/admin/models/discussion.php');
	check((bool) preg_match('~\n\tpublic function setitemstate\(.*?\n\t\}\r?\n~s', $source, $method), 'the state change of the model is found');
	eval('class ModelDouble extends FlexicontentModelDiscussionParent { public static function autoTranslate($ids) {} '
		. preg_replace('~require_once[^;]+;~', '', $method[0]) . ' }');

	$model = new ModelDouble;
	check($model->setitemstate(1, -2) === true && $model->states === array(array(array(1, 2, 3), -2)), 'trash: the comment with all its replies');
	$model->states = array();
	$model->setitemstate(1, 0);
	$model->setitemstate(1, 1);
	check($model->states === array(array(1, 0), array(1, 1)), 'other states: the comment only');


	/* *** Removing the imported comments *** */

	$db->exec('DELETE FROM x_flexicontent_comments');
	$jc = array('import_source' => 'jcomment');
	$add(1, 1, 0, $jc + array('thread_id' => 1));
	$add(2, 1, 1, $jc + array('thread_id' => 1, 'depth' => 1));
	// Written on the site: 3 answers the imported reply, 4 answers 3, 5 answers 4. 6 answers the imported comment. 7 and 8 are not related
	$add(3, 1, 2, array('thread_id' => 1, 'depth' => 2));
	$add(4, 1, 3, array('thread_id' => 1, 'depth' => 3));
	$add(5, 1, 4, array('thread_id' => 1, 'depth' => 4));
	$add(6, 1, 1, array('thread_id' => 1, 'depth' => 1));
	$add(7, 1, 0, array('thread_id' => 7));
	$add(8, 1, 7, array('thread_id' => 7, 'depth' => 1));

	$left = function () use ($db) {
		return array_map('array_values', $db->query('SELECT id, parent_id, thread_id, depth FROM x_flexicontent_comments ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
	};

	check(FlexicontentDiscussionImportJcomment::undo() === 2, 'the number of the removed comments');
	check($left() == array(array(3, 0, 3, 0), array(4, 3, 3, 1), array(5, 4, 3, 2), array(6, 0, 6, 0), array(7, 0, 7, 0), array(8, 7, 7, 1)),
		'the replies of the visitors became comments with their own replies: ' . json_encode($left()));
	check(FlexicontentDiscussionImportJcomment::undo() === 0 && count($left()) === 6, 'nothing left to remove');


	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "discussion-hidden-replies: $checks checks passed\n";
}
