<?php
/**
 * App manager: a value that is exported and imported again is the same value, and the fields of an imported type that are
 * not in the file are left out with a message. Runs the real export and import code of the model.
 *
 *   php tests/app-manager-roundtrip.php
 */
namespace Joomla\CMS\MVC\Model { class ListModel { public $_db; public function __construct($config = array()) {} } }
namespace Joomla\CMS\Language { class Text { public static function sprintf($text, ...$values) { return $text . ' ' . implode(' ', $values); } } }
namespace Joomla\CMS {
	class Factory {
		public static $db, $messages = array();
		public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; }
		public static function getApplication() { return new class { public function enqueueMessage($text, $type) { Factory::$messages[] = "$type: $text"; } }; }
	}
}
namespace {
	use Joomla\CMS\Factory;

	define('_JEXEC', 1);
	require dirname(__DIR__) . '/admin/models/appsman.php';

	Factory::$db = $db = new class {
		public $rows = array();
		public function getNullDate() { return '0000-00-00 00:00:00'; }
		public function setQuery($sql) { return $this; }
		public function loadColumn() { return array('1', '2'); }
		public function insertObject($table, $row) {
			$key = $row->field_id . '-' . $row->type_id;
			if (isset($this->rows[$key])) throw new RuntimeException("Duplicate entry '$key'");
			$this->rows[$key] = (array) $row;
		}
	};
	$model = (new ReflectionClass("FlexicontentModelAppsman"))->newInstanceWithoutConstructor();
	$model->_db = $db;

	// The way the controller reads a value of a row
	$controller = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/admin/controllers/appsman.php'));
	$failures = array(); $checks = 0;
	$check = function ($ok, $what) use (&$failures, &$checks) { $checks++; if (!$ok) $failures[] = $what; };

	if (!preg_match('~foreach \(\$row as \$col => \$val\)\n\s*\{\n\s*(\$val = .*?;)\n~', $controller, $read)
		|| !preg_match('~(\$attribs = .*?;)\n\s*flexicontent_security::assertTrusted~', $controller, $trusted))
	{
		throw new RuntimeException('The import code was not found');
	}

	foreach (array("Line one\nLine two", "Windows\r\nlines\r\n\r\nend", "\n", null, 'NULL', '', '"', '"quoted"', 'ends with "yes"', "it's", 'C:\new\0\\', '\\n', '<b>a & b</b> &amp; "c"',
		'{"text":"a\nb","path":"c:\\\\d"}', "tab\tand é 日本") as $value)
	{
		$xml = simplexml_load_string('<conf>' . $model->create_XML_records(array(array('id' => 5, 'text' => $value)), '#__flexicontent_fields', 'id') . '</conf>');
		$val = $xml->rows->row->text;
		eval($read[1]);
		$check($val === $value, json_encode($value) . ' is imported as ' . json_encode($val));

		// The check of the settings of the import sees the same text as the one that is stored
		$value2 = $value; $value = $xml->rows->row->text;
		eval($trusted[1]);
		$check($attribs === (string) $value2, json_encode($value2) . ' is checked as ' . json_encode($attribs));
	}

	// Type 7: core fields 1 and 2, custom fields 50 (in the file) and 60, 61 (not in the file)
	$rows = array();
	foreach (array(1, 2, 50, 60, 61) as $n => $field) $rows[] = array('field_id' => $field, 'type_id' => 7, 'ordering' => $n + 1);
	$xml   = simplexml_load_string('<conf>' . $model->create_XML_records($rows, '#__flexicontent_fields_type_relations', 'type_id') . '</conf>');
	$error = '';

	foreach (array('with one field' => array(array('50' => 90), array('1-20', '2-20', '90-20'), 2), 'without fields' => array(array(), array('1-20', '2-20'), 3)) as $case => list($fields, $expected, $skipped))
	{
		$db->rows = Factory::$messages = array(); $error = '';
		ob_start();
		try { @$model->doImport_flexicontent_fields_type_relations($xml->rows->row, array('flexicontent_types' => array('7' => 20)) + ($fields ? array('flexicontent_fields' => $fields) : array())); }
		catch (RuntimeException $e) { $error = $e->getMessage(); }
		ob_end_clean();
		$check($error === '' && array_map('strval', array_keys($db->rows)) === $expected, "a file $case: " . json_encode(array_keys($db->rows)) . " $error");
		$check(Factory::$messages === array("warning: FLEXI_APPSMAN_IMPORT_FIELDS_NOT_IN_FILE $skipped"), "a file $case: " . json_encode(Factory::$messages));
	}

	$check(($db->rows['2-20']['ordering'] ?? null) === '2', 'the order of the fields is kept');
	$check(strpos(file_get_contents(dirname(__DIR__) . '/admin/language/en-GB/en-GB.com_flexicontent.ini'), 'FLEXI_APPSMAN_IMPORT_FIELDS_NOT_IN_FILE="') !== false, 'the message has a text');

	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "app-manager-roundtrip: $checks checks passed\n";
}
