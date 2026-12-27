<?php
/**
 * Changing the access level of a record in a list changes nothing else: a category keeps an alias that a category under
 * another parent has too. Runs the real method with the real alias check of the tables, on SQLite.
 *
 *   php tests/access-keeps-alias.php
 */
namespace Joomla\CMS {
	class Factory { public static function getApplication() { return new class { public function enqueueMessage($text, $type = '') {} }; } }
}
namespace Joomla\CMS\Component { class ComponentHelper { public static function getParams($name) { return new class { public function get($key, $default = null) { return $default; } }; } } }
namespace Joomla\CMS\Language { class Text { public static function _($text) { return $text; } public static function sprintf($text, ...$values) { return $text; } } }
namespace {
	define('_JEXEC', 1);
	$cut = function ($file, $name) {
		$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $file));
		if (!preg_match('~\n\t(?:public|protected) function ' . $name . '\(.*?\n\t\}\n~s', $source, $match)) throw new RuntimeException("$name was not found in $file");
		return $match[0];
	};

	$db = new class extends PDO {
		private $sql = '';
		public function __construct() { parent::__construct('sqlite::memory:'); $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
		public function getQuery($new) { return new class {
			public $text = '', $where = array();
			public function select($text) { $this->text = "SELECT $text"; return $this; }
			public function from($text) { $this->text .= " FROM $text"; return $this; }
			public function where($text) { $this->where[] = $text; return $this; }
			public function __toString() { return $this->text . ' WHERE ' . implode(' AND ', $this->where); }
		}; }
		public function quoteName($name) { return $name; }
		#[\ReturnTypeWillChange]
		public function quote($value, $type = 2) { return parent::quote((string) $value); }
		public function setQuery($sql) { $this->sql = str_replace('#__', '', (string) $sql); return $this; }
		public function loadResult() { return $this->query($this->sql)->fetchColumn(); }
	};
	$db->exec('CREATE TABLE categories (id INTEGER, parent_id INTEGER, title TEXT, alias TEXT, access INTEGER)');
	$db->exec("INSERT INTO categories VALUES (1, 10, 'News', 'news', 1), (2, 20, 'News', 'news', 1), (3, 20, 'Наука', 'наука', 1), (4, 20, 'Plain', 'plain', 1)");

	eval('class RecordTable { public $_db, $id, $title, $alias, $access, $language = "*", $_title = "title", $_alias = "alias", $_records_dbtbl = "categories", $_record_name = "category", $_NAME = "CATEGORY", $_allow_underscore = false, $_force_ascii_alias = false;
		public function load($id) { foreach ($this->_db->query("SELECT id, title, alias, access FROM categories WHERE id = " . (int) $id)->fetch(PDO::FETCH_ASSOC) as $name => $value) $this->$name = $value; return true; }
		public function store() { return $this->_db->prepare("UPDATE categories SET title = ?, alias = ?, access = ? WHERE id = ?")->execute(array($this->title, $this->alias, $this->access, $this->id)); }
		public function getError() { return ""; } public function setError($error) {}
		public function stringURLSafe($text, $language, $ascii) { return trim(preg_replace("~[^a-z0-9-]+~", "-", strtolower($text)), "-") ?: "x"; }
		public function check() { return $this->_check_record((object) array("automatic_alias" => true)); }'
		. $cut('admin/tables/flexicontent_basetable_trait.php', '_check_record') . '}
	class RecordList { public $records_jtable = "flexicontent_categories", $db, $events = array(); public function getTable($name, $prefix) { $table = new RecordTable; $table->_db = $this->db; return $table; } public function setError($error) {}
		public function _triggerFinderSaveEvent($name, $context, $table) { $this->events[] = "$name $table->id $table->access"; }'
		. $cut('admin/models/base/baselist.php', 'saveaccess') . '}');

	$list = new RecordList;
	$list->db = $db;
	$ok = $list->saveaccess(2, 3) && $list->saveaccess(array(3, 4), array(3 => 5, 4 => 6));
	$rows = $db->query("SELECT id || ' ' || title || ' ' || alias || ' ' || access FROM categories ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);

	if (!$ok || $rows !== array('1 News news 1', '2 News news 3', '3 Наука наука 5', '4 Plain plain 6')
		|| $list->events !== array('onFinderBeforeSave 2 3', 'onFinderAfterSave 2 3', 'onFinderBeforeSave 3 5', 'onFinderAfterSave 3 5', 'onFinderBeforeSave 4 6', 'onFinderAfterSave 4 6'))
	{
		fwrite(STDERR, 'FAILED: ' . json_encode(array($rows, $list->events), JSON_UNESCAPED_UNICODE) . "\n");
		exit(1);
	}

	echo "access-keeps-alias: 3 access levels changed, nothing else\n";
}
