<?php
/**
 * Values of fields that a save does not change must stay as they are stored.
 *
 *   php tests/kept-field-values.php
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

	eval('class KeptModel {' . source_part('admin/models/parentclassitem.php', "\tprotected static \$formInputTypes", "\t/**\n\t * Field types that are checked by checkRequiredFields")
		. method_source('admin/models/parentclassitem.php', 'isFormInputOnly') . method_source('admin/models/parentclassitem.php', 'getStoredRows') . '
		public function only($type, $params = array()) { return $this->isFormInputOnly((object) array("iscore" => 0, "field_type" => $type, "parameters" => new KeptParams($params))); }
		public function rows($value) { $field = (object) array("value" => $value); return array($this->getStoredRows($field), !empty($field->use_suborder)); } }
		class KeptParams { private $v; public function __construct($v) { $this->v = $v; } public function get($n, $d = null) { return $this->v[$n] ?? $d; } }');
	$model = new KeptModel;
	foreach (array('subform', 'email', 'text', 'checkbox', 'date', 'weblink') as $type) $same(true, $model->only($type), "$type: the stored value is not handled as form input");
	foreach (array('image', 'file', 'relation', 'account_via_submit', 'some_other_plugin') as $type) $same(false, $model->only($type), "$type: its handler does more, it is still called");
	$same(false, $model->only('date', array('date_source' => 3)), 'a date field that sets the current time is still called');

	$same(array(array('{"name":"Ann"}'), false), $model->rows(array('{"name":"Ann"}')), 'a stored text stays the same');
	$same(array(array('a', null, 'c'), false), $model->rows(array(0 => 'a', 2 => 'c')), 'an empty row in a field group keeps its place');
	$same(array(array(array('a'), array('b', 'c'), array(), array('c')), true), $model->rows(array(0 => 'a', 1 => array('b', 'c'), 3 => 'c')), 'rows of several values');
	$same(array(array(), false), $model->rows(null), 'no value');

	// The loop of saveFields(): what is given to the handler of the field, and what is not
	$loop = source_part('admin/models/parentclassitem.php', "\t\t\t\$maintain_dbval = false;\n", "\t\t\t// Force array for field values");
	eval('class KeptLoop extends KeptModel { public $copiedFieldValues = array(); public function run($field, $data, $hidden, $changed_fields, $isNew) { $is_hidden_fe = $hidden; $is_hidden_be = false; $is_editable = true; $core_via_post = $postdata = $kept_dbvals = array(); foreach (array($field) as $field) { ' . $loop . ' return array("handled", $postdata[$field->name]); } return array("kept", $postdata[$field->name]); } }');
	$model = new KeptLoop;
	$field = static function () { return (object) array('id' => 5, 'name' => 'f', 'iscore' => 0, 'field_type' => 'email', 'value' => array('stored'), 'parameters' => new KeptParams(array())); };
	$data  = array('custom' => array('f' => array('given')));
	$same(array('handled', array('given')), $model->run($field(), $data, false, null, false), 'the item form');
	$same(array('kept', array('stored')), $model->run($field(), $data, true, null, false), 'a field that is hidden in the form');
	$same(array('kept', array('stored')), $model->run($field(), $data, false, array('other'), false), 'a batch change of another field');
	$same(array('handled', array('given')), $model->run($field(), $data, false, array('f'), false), 'a batch change of this field');
	$same(array('handled', array('given')), $model->run($field(), $data, false, array('other'), true), 'a new item has nothing to keep');
	$model->copiedFieldValues = array(5 => array('of the copied item')); $new = $field(); $new->value = array();
	$same(array('kept', array('of the copied item')), $model->run($new, $data, true, null, true), 'save as copy: a hidden field gets the value of the copied item');

	$items = file_get_contents(dirname(__DIR__) . '/admin/controllers/items.php'); $import = file_get_contents(dirname(__DIR__) . '/admin/controllers/import.php'); $system = file_get_contents(dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php');
	$same(array(2, 1, 1), array(substr_count($items, '->changedCustomFields = '), substr_count($import, '->changedCustomFields = '), substr_count($system, '->changedCustomFields = ')), 'batch, single update, CSV import and the article form name the fields that they change');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
