<?php
/**
 * Item save: the core fields (title, description, tags, categories ...) are indexed again after the item was stored,
 * because their index text is read from the database and the first indexing runs before the new values are stored.
 * Runs the real reindexCoreFields() of the item model with stub handlers and a recording database.
 */
define('_JEXEC', 1);

$source = file_get_contents(__DIR__ . '/../admin/models/parentclassitem.php');

if (!preg_match('/^\tprotected function reindexCoreFields\(.*?^\t\}\R/ms', $source, $method))
{
	throw new RuntimeException('reindexCoreFields() is missing: the core fields are indexed only before the item is stored');
}

// The stored item, as the database holds it after the save
final class StoredItem
{
	public static $values = array();
	public static $handlerCalls = array();
	public static $basicIndex = null;
}

final class FlexicontentFields
{
	// Field 6 (title) has its own advanced index table
	public static function getSearchFields($key, $indexer, $search_fields, $content_types, $load_params, $item_id, $search_type)
	{
		if ($key !== 'id' || $indexer !== 'advanced' || $search_type !== 'filter') throw new RuntimeException('Unexpected search fields request');
		return array(6 => (object) array('id' => 6));
	}
}

final class FLEXIUtilities
{
	// As the real handlers of core fields: the text comes from the database, and nothing is set for a field without values
	public static function call_FC_Field_Func($type, $func, $args)
	{
		$field = $args[0];
		$item  = $args[2];
		StoredItem::$handlerCalls[] = $type . ':' . $func . ':' . $field->name;
		$text = isset(StoredItem::$values[$field->name]) ? StoredItem::$values[$field->name] : null;

		if ($func === 'onIndexAdvSearch')
		{
			$field->ai_query_vals = array();
			if ($field->isadvsearch && $text !== null) $field->ai_query_vals[] = '(' . $field->id . ',' . $item->id . ",0,'" . $text . "','0')";
		}
		elseif (!$field->issearch)
		{
			$field->search = array();
		}
		elseif ($text !== null)
		{
			$field->search[$item->id] = $text;
		}
	}
}

final class flexicontent_db
{
	public static function replaceBasicSearchIndex($item_ids, array $rows) { StoredItem::$basicIndex = array($item_ids, $rows); }
}

eval('final class ItemModelFixture
{
	public $_db;
	public $_cparams;
	' . $method[0] . '
	public function run($item) { $this->reindexCoreFields($item); }
}');

$field = function ($id, $name, $iscore, $issearch, $isadvsearch, $search) {
	return (object) array('id' => $id, 'name' => $name, 'iscore' => $iscore, 'issearch' => $issearch, 'isadvsearch' => $isadvsearch,
		'postdata' => array(), 'search' => $search, 'ai_query_vals' => array('(stale)'));
};

$run = function ($prefix) use ($field) {
	// What saveFields() left on the fields: the text of the core fields is the one of the previous save
	$item = (object) array('id' => 59, 'search_index' => 'old description | old title | canard | posted custom text', 'fields' => array(
		'text'     => $field(1, 'text', 1, 1, 0, array(59 => 'old description')),
		'title'    => $field(6, 'title', 1, 1, 1, array(59 => 'old title')),
		'tags'     => $field(14, 'tags', 1, 1, 0, array(59 => 'canard')),
		'state'    => $field(10, 'state', 1, 0, 0, array()),
		'accroche' => $field(16, 'accroche', 0, 1, 1, array(59 => 'posted custom text')),
		'empty'    => $field(17, 'empty', 0, 1, 0, array(59 => '')),
	));

	// The save changed the title and the description and removed the last tag
	StoredItem::$values = array('text' => 'new description', 'title' => 'new title', 'state' => 'Published');
	StoredItem::$handlerCalls = array();
	StoredItem::$basicIndex = null;

	$model = new ItemModelFixture;
	$model->_cparams = new class($prefix) {
		public function __construct(private $prefix) {}
		public function get($name, $default = null) { return $name === 'add_search_prefix' ? $this->prefix : $default; }
	};
	$model->_db = new class {
		public $queries = array();
		public function Quote($text) { return "'" . addslashes($text) . "'"; }
		public function setQuery($query) { $this->queries[] = $query; return $this; }
		public function execute() { return true; }
	};
	$model->run($item);

	return array($item, $model->_db->queries);
};

$checks = 0;
$same = function ($expected, $actual, $what) use (&$checks) {
	if ($expected !== $actual)
	{
		throw new RuntimeException($what . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
	}

	$checks++;
};

list($item, $queries) = $run(0);

// Only the core fields are indexed again, the text of the other fields is the one built from the posted values
$same(array(
	'core:onIndexAdvSearch:text', 'core:onIndexSearch:text', 'core:onIndexAdvSearch:title', 'core:onIndexSearch:title',
	'core:onIndexAdvSearch:tags', 'core:onIndexSearch:tags', 'core:onIndexAdvSearch:state', 'core:onIndexSearch:state',
), StoredItem::$handlerCalls, 'handlers called');

// New title and description, no text of the removed tag, the fields in their order
$same('new description | new title | posted custom text', $item->search_index, 'basic index text');
$same(array(array(59), array(59 => array(1 => 'new description', 6 => 'new title', 16 => 'posted custom text'))), StoredItem::$basicIndex, 'basic index by field');
$same(true, in_array("UPDATE #__flexicontent_items_ext SET search_index = 'new description | new title | posted custom text' WHERE item_id = 59", $queries, true), 'basic index is stored');

// Advanced index: the records of the core fields are replaced, those of the other fields are left alone
$joined = implode("\n", $queries);
$same(true, strpos($joined, 'DELETE FROM #__flexicontent_advsearch_index WHERE item_id = 59 AND field_id = 6') !== false, 'old advanced records of the title are removed');
$same(true, strpos($joined, "INSERT INTO #__flexicontent_advsearch_index (field_id,item_id,extraid,search_index,value_id) VALUES (6,59,0,'new title','0')") !== false, 'new advanced record of the title');
$same(true, strpos($joined, 'DELETE FROM #__flexicontent_advsearch_index_field_6 WHERE item_id = 59') !== false, 'own index table of the title is cleared');
$same(true, strpos($joined, "INSERT INTO #__flexicontent_advsearch_index_field_6 (field_id,item_id,extraid,search_index,value_id) VALUES (6,59,0,'new title','0')") !== false, 'own index table of the title is filled');
$same(false, strpos($joined, 'stale'), 'no record of the first indexing is stored again');
$same(false, strpos($joined, 'field_id = 16'), 'advanced records of a custom field are not removed');
$same(false, strpos($joined, '_field_16'), 'own index table of a custom field is not touched');
$same(true, strpos($joined, 'DELETE FROM #__flexicontent_advsearch_index WHERE item_id = 59 AND field_id = 14') < strpos($joined, 'UPDATE #__flexicontent_items_ext'), 'queries are run in order');
$same(false, (bool) preg_match('/DELETE FROM #__flexicontent_advsearch_index WHERE item_id = 59\s*$/m', $joined), 'the whole advanced index of the item is not removed');

// "Small / common words searchable": the stored text has the word prefix
list($item) = $run(1);
$same('vvvnew vvvdescription | vvvnew vvvtitle | vvvposted vvvcustom vvvtext', $item->search_index, 'basic index text with the word prefix');

// store() runs it after the item, its tags and its categories were stored and before the after-save events
if (!preg_match('/^\tfunction store\(.*?^\t\}\R/ms', $source, $store))
{
	throw new RuntimeException('store() not found');
}

$apply   = strpos($store[0], '$this->applyCurrentVersion($item, $data, $createonly=false');
$reindex = strpos($store[0], '$this->reindexCoreFields($item)');
$events  = strpos($store[0], '$this->event_after_save');
$same(true, $apply !== false && $reindex !== false && $events !== false && $apply < $reindex && $reindex < $events, 'store() indexes the core fields after the item is stored');

echo 'PASS: ' . $checks . " checks, an item save indexes the core fields again after the item is stored\n";
