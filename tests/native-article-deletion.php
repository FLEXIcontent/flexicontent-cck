<?php
/**
 * An article deleted in Joomla's own Articles manager or by its Web Services leaves nothing behind in the tables of
 * FLEXIcontent, and a deletion by FLEXIcontent cleans up once. Runs the real cleanup on SQLite.
 *
 *   php tests/native-article-deletion.php
 */
namespace Joomla\CMS {
	final class Factory {
		public static $db;
		public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; }
	}
}
namespace Joomla\Utilities {
	final class ArrayHelper { public static function toInteger($values) { return array_map('intval', (array) $values); } }
}
namespace {
	use Joomla\CMS\Factory;

	define('_JEXEC', 1);
	define('JPATH_ROOT', dirname(__DIR__));
	define('FLEXI_J40GE', true);
	// The path of the installed files, seen from the package
	$installed = sys_get_temp_dir() . '/fc-native-deletion-' . getmypid();
	define('JPATH_ADMINISTRATOR', $installed);

	foreach (array('helpers/discussion/discussion.php', 'models/items.php', 'models/base/base.php') as $file)
	{
		mkdir(dirname("$installed/components/com_flexicontent/$file"), 0777, true);
		file_put_contents("$installed/components/com_flexicontent/$file", $file === 'helpers/discussion/discussion.php'
			? '<?php require_once ' . var_export(JPATH_ROOT . "/admin/$file", true) . ';' : '<?php');
	}

	register_shutdown_function(function () use ($installed) {
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($installed, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file)
		{
			$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($installed);
	});

	$failures = array(); $checks = 0;
	function check($ok, $what) { global $failures, $checks; $checks++; if (!$ok) $failures[] = $what; }

	Factory::$db = $db = new class extends PDO {
		private $text;
		public function __construct() { parent::__construct('sqlite::memory:'); $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
		public function getPrefix() { return 'x_'; }
		public function getServerType() { return 'mysql'; }
		public function getTableList() { return $this->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN); }
		public function quoteName($name) { return '"' . $name . '"'; }
		public function setQuery($sql) { $this->text = str_replace('#__', 'x_', (string) $sql); return $this; }
		public function execute() { return $this->exec($this->text) !== false; }
		public function loadColumn() { return $this->query($this->text)->fetchAll(PDO::FETCH_COLUMN); }
	};

	/** The real code of a method */
	$method = function ($file, $name) {
		$source = str_replace("\r\n", "\n", file_get_contents(JPATH_ROOT . '/' . $file));
		if (!preg_match('~\n\t(?:public|private) function ' . $name . '\(.*?\n\t\}\n~s', $source, $match))
		{
			fwrite(STDERR, "FAILED: $file has no $name(): the data of an article deleted by Joomla stays in the database\n");
			exit(1);
		}
		return $match[0];
	};

	// Every table of the component that belongs to an item, as the installer creates it, with the column of the item
	$tables = array('content_rating' => 'content_id', 'contentitem_tag_map' => 'content_item_id', 'workflow_associations' => 'item_id',
		'content_frontpage' => 'content_id', 'flexicontent_items_tmp' => 'id', 'flexicontent_file_usage' => 'id');
	$sql = file_get_contents(JPATH_ROOT . '/admin/installation/install.mysql.utf8.sql');
	preg_match_all('~CREATE TABLE IF NOT EXISTS `#__(\w+)` \((.*?)\n\)~s', $sql, $created, PREG_SET_ORDER);

	foreach ($created as $table)
	{
		if (preg_match('~^\s*`(item_id|itemid|content_id)`~m', $table[2], $column)) $tables[$table[1]] = $column[1];
	}

	$tables += array('flexicontent_expiry_mail' => 'item_id', 'flexicontent_basicsearch_index' => 'item_id', 'flexicontent_advsearch_index_field_12' => 'item_id');
	check(count($tables) >= 21 && isset($tables['flexicontent_reviews'], $tables['flexicontent_favourites']), 'the tables of the installer are read: ' . count($tables));

	$extra = array('flexicontent_reviews' => "id INTEGER, type TEXT DEFAULT 'item'", 'flexicontent_comments' => 'id INTEGER', 'flexicontent_favourites' => 'type INTEGER DEFAULT 0',
		'flexicontent_file_usage' => "context TEXT DEFAULT 'com_content.article'", 'contentitem_tag_map' => "type_alias TEXT DEFAULT 'com_content.article'", 'workflow_associations' => "extension TEXT DEFAULT 'com_content.article'");

	foreach ($tables as $table => $column) $db->exec("CREATE TABLE x_$table ($column INTEGER" . (isset($extra[$table]) ? ', ' . $extra[$table] : '') . ')');
	foreach (array('reviews_useful' => 'review_id', 'reviews_translations' => 'review_id', 'comments_votes' => 'comment_id', 'comments_reactions' => 'comment_id', 'comments_translations' => 'comment_id') as $table => $column)
		$db->exec("CREATE TABLE x_flexicontent_$table ($column INTEGER)");

	$fill = function () use ($db, $tables) {
		foreach ($db->getTableList() as $table) $db->exec("DELETE FROM $table");
		foreach (array(3, 8, 9) as $item)
		{
			foreach ($tables as $table => $column) $db->exec("INSERT INTO x_$table ($column) VALUES ($item)");
			$db->exec("UPDATE x_flexicontent_reviews SET id = content_id + 100");
			$db->exec("UPDATE x_flexicontent_comments SET id = content_id + 200");
			foreach (array('useful', 'translations') as $table) $db->exec("INSERT INTO x_flexicontent_reviews_$table VALUES ($item + 100)");
			foreach (array('votes', 'reactions', 'translations') as $table) $db->exec("INSERT INTO x_flexicontent_comments_$table VALUES ($item + 200)");
		}
		// The same numbers, but not of an item
		$db->exec('INSERT INTO x_flexicontent_favourites (itemid, type) VALUES (3, 1)');
		$db->exec("INSERT INTO x_flexicontent_file_usage (id, context) VALUES (3, 'com_content.category')");
	};
	$left = function () use ($db) {
		$rows = array();
		foreach ($db->getTableList() as $table) $rows[$table] = $db->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_NUM);
		return $rows;
	};
	$expect = function (array $gone) use ($db, $fill, $left) {
		$fill();
		$rows = $left();
		foreach ($rows as $table => &$list) $list = array_values(array_filter($list, function ($row) use ($gone, $table) {
			if (in_array($row, array(array(3, 1), array(3, 'com_content.category')), false)) return true;
			return !in_array($row[0] % 100, $gone);
		}));
		return $rows;
	};
	$compare = function ($expected, $what) use ($left) {
		foreach ($left() as $table => $rows) check($rows == $expected[$table], "$what: $table " . json_encode($rows) . ', expected ' . json_encode($expected[$table]));
	};

	eval('use Joomla\Utilities\ArrayHelper; class FCModelAdmin { public static $internal = false; public static function internalContentEvents($set = null) { $was = self::$internal; if ($set !== null) self::$internal = (bool) $set; return $was; } }
		class FlexicontentModelItems { public $_db, $event_after_delete = "onContentAfterDelete", $event_context = "com_content.article"; public static $calls = 0; public function __construct() { $this->_db = \Joomla\CMS\Factory::$db; self::$calls++; }'
		. $method('admin/models/items.php', 'finishImageDeletion') . $method('admin/models/items.php', 'deleteItemData') . '}
		class SystemPlugin { private $articleImagePlans = array(); public $loaded = 0; private function _loadFcHelpersAndLanguage() { $this->loaded++; }'
		. $method('plugins/system/flexisystem/flexisystem.php', 'onContentAfterDelete') . $method('plugins/system/flexisystem/flexisystem.php', '_isInternalEvent') . '}');

	$db->exec('CREATE TABLE x_content (id INTEGER PRIMARY KEY)');
	$plugin = new SystemPlugin;

	// An after event is possible even though the article still exists.
	$expected = $expect(array()); $fill();
	$db->exec('INSERT INTO x_content VALUES (3)');
	$expected['x_content'] = array(array(3));
	$plugin->onContentAfterDelete('com_content.article', (object) array('id' => 3));
	$compare($expected, 'article still present after event');


	// Joomla deletes item 3
	$expected = $expect(array(3)); $fill();
	$plugin->onContentAfterDelete('com_content.article', (object) array('id' => '3'));
	$compare($expected, 'article 3 deleted by Joomla');

	// Several at once, and nothing for other records or without an id
	$expected = $expect(array(3, 8)); $fill();
	(new FlexicontentModelItems)->deleteItemData(array('3', 8, 0));
	$compare($expected, 'items 3 and 8');

	$expected = $expect(array()); $fill(); $calls = FlexicontentModelItems::$calls;
	$plugin->onContentAfterDelete('com_content.category', (object) array('id' => 3));
	$plugin->onContentAfterDelete('com_content.article', (object) array('id' => null));
	(new FlexicontentModelItems)->deleteItemData(array());
	$compare($expected, 'nothing to remove');

	// FLEXIcontent's own deletion: cleaned once by the model, its events are left alone by the plugin, also when one fails
	$delete = $method('admin/models/items.php', 'delete');
	$start  = strpos($delete, "\t\t\$this->deleteItemData(\$cid);");
	check($start !== false && substr_count($delete, 'DELETE FROM #__flexicontent_') === 0, 'the deletion of items uses the shared cleanup');
	$model = new class($plugin) extends FlexicontentModelItems {
		public $cleaned = 0, $events = 0, $fail = false;
		public function __construct(public $plugin) { parent::__construct(); }
		public function deleteItemData(array $cid) { $this->cleaned++; }
		public function triggerEvent($name, $arguments) { $this->events++; $this->plugin->onContentAfterDelete(...$arguments); if ($this->fail) throw new RuntimeException('other plugin'); }
		public function run($code, $cid) { $app = $this; $error = ''; $record_arr = array_map(function ($id) { return (object) array('id' => $id); }, $cid); return eval($code); }
	};
	$tail  = preg_replace('~\}\s*$~', '', substr($delete, $start));
	$calls = FlexicontentModelItems::$calls;
	check($model->run($tail, array(3, 8)) === true, 'the deletion succeeds');
	check($model->cleaned === 1 && $model->events === 2 && FlexicontentModelItems::$calls === $calls, 'cleaned once: ' . json_encode(array($model->cleaned, $model->events, FlexicontentModelItems::$calls - $calls)));
	check(FCModelAdmin::$internal === false, 'later events are handled again');
	$model->fail = true;
	try { $model->run($tail, array(3)); } catch (RuntimeException $e) {}
	check(FCModelAdmin::$internal === false, 'later events are handled again after an error');

	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "native-article-deletion: $checks checks passed\n";
}
