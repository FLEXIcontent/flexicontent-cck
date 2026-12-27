<?php
/**
 * Deleting items or fields removes their comments with votes, reactions, translations and subscriptions, and nothing else.
 * Runs the real class against real tables (SQLite), no bootstrap.
 *
 *   php tests/discussion-deleted-items.php
 */
namespace Joomla\CMS {
	final class Factory
	{
		public static $db;
		public static function getContainer() { return new class { public function get($service) { return Factory::$db; } }; }
	}
}
namespace Joomla\Database { interface DatabaseInterface {} }
namespace {
	use Joomla\CMS\Factory;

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
	$checks = 0; $failures = array();
	function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }

	Factory::$db = $db = new Db;
	require JPATH_ROOT . '/admin/helpers/discussion/discussion.php';

	$db->exec('CREATE TABLE x_flexicontent_comments (id INTEGER PRIMARY KEY, field_id INTEGER, content_id INTEGER)');
	$db->exec('CREATE TABLE x_flexicontent_comments_subscriptions (id INTEGER PRIMARY KEY, field_id INTEGER, content_id INTEGER)');

	foreach (array('votes', 'reactions', 'translations') as $table)
	{
		$db->exec("CREATE TABLE x_flexicontent_comments_$table (comment_id INTEGER)");
	}

	// 4500 comments, a third each: item 1 field 7, item 2 field 7, item 2 field 8 (more than one step of the deletion each)
	$db->beginTransaction();

	for ($id = 1; $id <= 4500; $id++)
	{
		$row = array('id' => $id, 'field_id' => $id % 3 === 2 ? 8 : 7, 'content_id' => $id % 3 === 0 ? 1 : 2);
		$db->insert('flexicontent_comments', $row);
		$db->insert('flexicontent_comments_subscriptions', $row);

		foreach (array('votes', 'reactions', 'translations') as $table)
		{
			$db->insert('flexicontent_comments_' . $table, array('comment_id' => $id));
		}
	}

	$db->commit();

	$count = function () use ($db) {
		return array_map(function ($table) use ($db) { return (int) $db->query('SELECT COUNT(*) FROM x_flexicontent_comments' . $table)->fetchColumn(); },
			array('', '_votes', '_reactions', '_translations', '_subscriptions'));
	};
	$orphans = function () use ($db) {
		$n = 0;
		foreach (array('votes', 'reactions', 'translations') as $table) $n += (int) $db->query("SELECT COUNT(*) FROM x_flexicontent_comments_$table WHERE comment_id NOT IN (SELECT id FROM x_flexicontent_comments)")->fetchColumn();
		return $n;
	};

	$D = 'FlexicontentDiscussion';
	$D::deleteOf('content_id', array());
	$D::deleteOf('content_id', array(0, 'x'));
	$D::deleteOf('id', array(1, 2));
	check($count() === array_fill(0, 5, 4500), 'nothing given, or another column: nothing is deleted');

	$D::deleteOf('content_id', array('1', 99));
	check($count() === array_fill(0, 5, 3000) && !$orphans(), 'an item: its comments with everything that belongs to them: ' . json_encode($count()));
	check(!(int) $db->query('SELECT COUNT(*) FROM x_flexicontent_comments WHERE content_id = 1')->fetchColumn(), 'the comments of the other item stay');

	$D::deleteOf('field_id', array(8));
	check($count() === array_fill(0, 5, 1500) && !$orphans(), 'a field: its comments with everything that belongs to them');
	check(!(int) $db->query('SELECT COUNT(*) FROM x_flexicontent_comments WHERE field_id = 8')->fetchColumn(), 'the comments of the other field stay');

	// The deletion of items and of fields use it
	foreach (array('items' => array('deleteItemData', 'content_id'), 'fields' => array('delete_relations', 'field_id')) as $model => $use)
	{
		preg_match('~\n\tpublic function ' . $use[0] . '\(.*?\n\t\}\r?\n~s', file_get_contents(JPATH_ROOT . "/admin/models/$model.php"), $method);
		check(strpos($method[0] ?? '', "FlexicontentDiscussion::deleteOf('" . $use[1] . "', \$cid)") !== false, "the deletion of $model removes the comments");
	}


	// An item that cannot be deleted: the data of the items that were deleted before it is removed, the others keep theirs
	eval('namespace Joomla\CMS\Table; final class Content { public static $broken, $deleted = array(); public function __construct($db) {} public function load($id) { return true; }
		public function getError() { return self::$broken[1]; }
		public function delete($id) { if ($id !== self::$broken[0]) { self::$deleted[] = $id; return true; } if (self::$broken[2]) throw new \RuntimeException("locked"); return false; } }');
	$source = str_replace("\r\n", "\n", file_get_contents(JPATH_ROOT . '/admin/models/items.php'));
	$start  = strpos($source, "\t\t\$deleted = array();", strpos($source, 'public function delete('));
	$code   = substr($source, $start, strpos($source, '// Delete the language associations', $start) - $start);
	$model  = new class($code) {
		public $error;
		public function __construct(private $code) {}
		public function setError($error) { $this->error = $error; }
		public function run(array $cid) {
			$cid_list = implode(',', $cid);
			$record_arr = array_map(function ($id) { return (object) array('id' => $id); }, $cid);
			$stopped = eval($this->code . ' return null;') === false;
			return array($stopped, $cid, $cid_list, array_column(array_values($record_arr), 'id'), $this->error);
		}
	};
	foreach (array(array(array(0, '', false), array(false, array(4, 5, 6), '4,5,6', array(4, 5, 6), null)), array(array(5, 'no', false), array(false, array(4), '4', array(4), 'no')),
		array(array(6, '', true), array(false, array(4, 5), '4,5', array(4, 5), 'locked')), array(array(4, 'no', false), array(true, array(4, 5, 6), '4,5,6', array(4, 5, 6), 'no'))) as list($broken, $expected))
	{
		\Joomla\CMS\Table\Content::$broken = $broken;
		$model->error = null;
		check(($got = $model->run(array(4, 5, 6))) === $expected, 'item ' . $broken[0] . ' cannot be deleted: ' . json_encode($got));
	}
	check(strpos($source, "return \$error === '';", $start) !== false, 'the failure is reported');


	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "discussion-deleted-items: $checks checks passed\n";
}
