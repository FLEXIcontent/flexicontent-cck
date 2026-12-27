<?php
/**
 * Fields manager: "Records" skips fields that have values, and no delete button removes a core field or its data.
 * Runs the real methods of the fields model and of its parent class against real tables (SQLite), no bootstrap.
 *
 *   php tests/delete-fields-in-use.php
 */
namespace Joomla\Utilities { final class ArrayHelper { public static function toInteger($a) { return array_map('intval', (array) $a); } } }
namespace {
	use Joomla\Utilities\ArrayHelper;

	function method($file, $name)
	{
		$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . $file));
		if (!preg_match('~\n\t(?:public |protected )?function ' . $name . '\(.*?\n\t\}\n~s', $source, $m)) throw new RuntimeException("$name not found in $file");
		return $m[0];
	}

	$db = new class extends PDO {
		private $sql;
		public function __construct() { parent::__construct('sqlite::memory:'); $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
		public function setQuery($sql) { $this->sql = str_replace('#__', 'x_', (string) $sql); return $this; }
		public function loadColumn() { return $this->query($this->sql)->fetchAll(PDO::FETCH_COLUMN); }
	};

	$db->exec('CREATE TABLE x_flexicontent_fields (id INTEGER, iscore INTEGER)');
	$db->exec('CREATE TABLE x_flexicontent_fields_item_relations (field_id INTEGER, item_id INTEGER)');
	$db->exec('INSERT INTO x_flexicontent_fields VALUES (7, 1), (14, 1), (20, 0), (21, 0)');
	$db->exec('INSERT INTO x_flexicontent_fields_item_relations VALUES (20, 1), (20, 2), (14, 1)');

	$db->exec('CREATE TABLE x_content (id INTEGER, version INTEGER)');
	$db->exec('CREATE TABLE x_flexicontent_items_versions (field_id INTEGER, item_id INTEGER, version INTEGER)');
	$db->exec('INSERT INTO x_content VALUES (1, 3)');
	$db->exec('INSERT INTO x_flexicontent_fields VALUES (22, 0), (23, 0)');
	$db->exec('INSERT INTO x_flexicontent_items_versions VALUES (22, 1, 4), (23, 1, 2)');

	$fields = '/admin/models/fields.php';
	eval('use Joomla\Utilities\ArrayHelper; class ListModel { public $_db;
		public function filterByPermission($cid, $action) { return array(); }' . method('/admin/models/base/baselist.php', 'canDoAction') . '}');
	eval('use Joomla\Utilities\ArrayHelper; class FieldsModel extends ListModel {' . method($fields, 'filterByCoreTypes') . method($fields, 'filterByAssignments')
		. (strpos(file_get_contents(dirname(__DIR__) . $fields), 'function canDoAction(') ? method($fields, 'canDoAction') : '') . '}');

	$model      = new FieldsModel;
	$model->_db = $db;
	$all        = array(7, 14, 20, 21, 22, 23);
	$failures   = array();

	// button => ids whose assignments are ignored, ids that must be skipped
	foreach (array('Records' => array(array(), array(7, 14, 20, 22)), 'Assignments, or both' => array($all, array(7, 14))) as $button => list($ignored, $expected))
	{
		$cid    = $all;
		$noauth = array();
		$locked = $ignored;
		$can    = $model->canDoAction($cid, $noauth, $locked, 'core.delete');
		$locked = array_map('intval', array_values($locked));
		sort($locked);
		if ($locked !== $expected || $can) $failures[] = "$button skips " . json_encode($locked) . ', expected ' . json_encode($expected);
	}

	$cid = array(21, 23); $noauth = $locked = array();
	if (!$model->canDoAction($cid, $noauth, $locked, 'core.delete')) $failures[] = 'a field without values can be deleted';

	$cid = $all; $noauth = $locked = array();
	if (!$model->canDoAction($cid, $noauth, $locked, -2)) $failures[] = 'moving to the trash is as before';

	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "delete-fields-in-use: passed\n";
}
