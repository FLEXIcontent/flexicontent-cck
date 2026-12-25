<?php
/**
 * A copy with translated texts must be found by the words of its own language: its search index is built from the
 * values of the copy, not taken over from the original. A plain copy still takes over the index of the original.
 *
 * Run: php tests/translated-copy-search-index.php
 */

namespace Joomla\Registry {
	class Registry
	{
		public $data;
		public function __construct($data) { $this->data = $data; }
	}
}

namespace {
	error_reporting(E_ALL);

	$source = file_get_contents(dirname(__DIR__) . '/admin/models/items.php');
	$fail   = static function ($label) { throw new \RuntimeException($label); };

	/** The searchable fields of the site, cached and shared by all calls like the real ones */
	class FlexicontentFields
	{
		public static $fields = array();
		public static $calls  = array();
		public static function getSearchFields(...$args) { self::$calls[] = $args; return self::$fields; }
	}

	/** Reads the text of the copy, as the index functions of the fields do when they get no values */
	class FLEXIUtilities
	{
		public static $values = array();
		public static $types  = array();
		public static function call_FC_Field_Func($type, $function, $args)
		{
			$field = $args[0];
			if ($function !== 'onIndexSearch') throw new \RuntimeException('Unexpected call: ' . $function);
			if ($args[1] !== null || $args[2] !== null) throw new \RuntimeException('The values must be read from the database');
			if (!$field->parameters instanceof \Joomla\Registry\Registry) throw new \RuntimeException('Field without parameters');
			self::$types[] = $type;
			foreach ($field->query_itemids as $id)
			{
				if ($field->items_data[$id]->language !== 'de-DE') throw new \RuntimeException('Wrong language for the word segmenter');
				$field->search[$id] = self::$values[$id][$field->id] ?? '';
			}
		}
	}

	class flexicontent_db
	{
		public static $rows = array();
		public static function replaceBasicSearchIndex($ids, array $rows) { self::$rows = array($ids, $rows); }
	}

	$start = strpos($source, 'private function indexCopiedItem(');
	if ($start === false) $fail('indexCopiedItem() not found');
	$code = str_replace("\r\n", "\n", substr($source, $start));
	$code = substr($code, 0, strpos($code, "\n\t}\n") + 3);

	eval('class CopyIndex {
		public $_db, $cparams;
		public function index($id, $language) { $this->indexCopiedItem($id, $language); }
		' . $code . '
	}');

	FlexicontentFields::$fields = array(
		1  => (object) array('id' => 1, 'iscore' => 1, 'field_type' => 'title', 'attribs' => '{}'),
		14 => (object) array('id' => 14, 'iscore' => 1, 'field_type' => 'tags', 'attribs' => '{}'),
		20 => (object) array('id' => 20, 'iscore' => 0, 'field_type' => 'text', 'attribs' => '{}'),
	);
	FLEXIUtilities::$values = array(
		77 => array(1 => 'Schönes Zebra', 20 => 'Fährt nach Köln'),
		78 => array(20 => "Peter's Rad"),
	);

	$model = new CopyIndex;
	$model->cparams = new class {
		public $prefix = 0;
		public function get($name, $default = null) { return $name === 'add_search_prefix' ? $this->prefix : $default; }
	};
	$model->_db = new class {
		public $sql = array();
		public function Quote($text) { return "'" . addslashes($text) . "'"; }
		public function setQuery($sql) { $this->sql[] = $sql; return $this; }
		public function execute() {}
	};

	$model->index(77, 'de-DE');
	if (FlexicontentFields::$calls[0][1] !== 'basic' || end(FlexicontentFields::$calls[0]) !== 'all-search') $fail('Not the fields of the text search');
	if (FLEXIUtilities::$types !== array('core', 'core', 'text')) $fail('Core fields have one handler');
	if (flexicontent_db::$rows !== array(array(77), array(77 => array(1 => 'Schönes Zebra', 20 => 'Fährt nach Köln')))) $fail('Index per field');
	if ($model->_db->sql !== array("UPDATE #__flexicontent_items_ext SET search_index = 'Schönes Zebra | Fährt nach Köln' WHERE item_id = 77")) $fail('Index of the item: ' . print_r($model->_db->sql, true));

	// A second copy: nothing of the first one is left in the shared fields
	$model->_db->sql = array();
	$model->index(78, 'de-DE');
	if (flexicontent_db::$rows !== array(array(78), array(78 => array(20 => "Peter's Rad")))) $fail('Second copy');
	if ($model->_db->sql[0] !== "UPDATE #__flexicontent_items_ext SET search_index = 'Peter\\'s Rad' WHERE item_id = 78") $fail('Quoting');
	if (isset(FlexicontentFields::$fields[1]->search) || isset(FlexicontentFields::$fields[1]->query_itemids)) $fail('The shared fields were changed');

	// Search word prefix of the component
	$model->_db->sql = array();
	$model->cparams->prefix = 1;
	$model->index(78, 'de-DE');
	if (strpos($model->_db->sql[0], "'vvvPeter\\'s vvvRad'") === false) $fail('Search prefix: ' . $model->_db->sql[0]);

	// Nothing to search: the text of the original must not stay
	$model->_db->sql = array();
	$model->index(79, 'de-DE');
	if ($model->_db->sql[0] !== "UPDATE #__flexicontent_items_ext SET search_index = '' WHERE item_id = 79") $fail('Empty index');

	// Where copyitems() uses it: after the categories and tags are stored, and only for copies with other texts
	$copy = substr($source, strpos($source, 'function copyitems('), strpos($source, 'function translateFieldValues(') - strpos($source, 'function copyitems('));
	if (!preg_match('/\$newTexts\s*=\s*\$translation \|\| \$translate_method > 1;\s*if \(!\$newTexts\)\s*\{\s*\$this->_db->setQuery\(\'INSERT IGNORE INTO #__flexicontent_basicsearch_index/', $copy)) $fail('A translated copy takes over the index of the original');
	$call = strpos($copy, '$this->indexCopiedItem(');
	if ($call === false || $call < strpos($copy, 'INTO #__flexicontent_tags_item_relations') || $call > strpos($copy, "'onFinderAfterSave'")) $fail('The index is not built after the tags and before Smart Search');

	echo "A translated copy is indexed with its own words\n";
}
