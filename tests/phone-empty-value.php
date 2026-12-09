<?php
/**
 * Run the real onBeforeSaveField() of the phone numbers field:
 * a value without any phone part must not be stored, wherever it is in the posted list.
 */
namespace Joomla\CMS {
	class Factory { public static function getApplication() { return (object) ['input' => new class { public function get($key, $default = '', $type = '') { return $default; } }]; } }
}
namespace {
	error_reporting(E_ALL);
	set_error_handler(static function ($severity, $message, $file, $line) {
		if (!(error_reporting() & $severity)) return false;
		throw new \ErrorException($message, 0, $severity, $file, $line);
	});
	define('_JEXEC', 1);
	define('JPATH_ADMINISTRATOR', __DIR__ . '/no-such-folder');

	class FCField { public function unserialize_array($value, ...$args) { return @unserialize($value, ['allowed_classes' => false]); } }
	class flexicontent_html { public static function dataFilter($value, ...$args) { return trim(strip_tags((string) $value)); } }
	class Params {
		private $data;
		public function __construct(array $data = []) { $this->data = $data; }
		public function get($key, $default = null) { return $this->data[$key] ?? $default; }
	}

	require __DIR__ . '/../plugins/flexicontent_fields/phonenumbers/phonenumbers.php';
	plgFlexicontent_fieldsPhonenumbers::$field_types = ['phonenumbers'];
	$plugin = (new \ReflectionClass('plgFlexicontent_fieldsPhonenumbers'))->newInstanceWithoutConstructor();

	$phone = static function ($phone1 = '', $phone2 = '', $phone3 = '', $label = '', $cc = '') { return compact('label', 'cc', 'phone1', 'phone2', 'phone3'); };

	// Save the posted values, return the numbers that would be stored, one text per value
	$save = static function (array $post, array $params = []) use ($plugin) {
		$field = (object) ['field_type' => 'phonenumbers', 'parameters' => new Params($params)];
		$file  = null;
		$item  = (object) ['id' => 5];
		$plugin->onBeforeSaveField($field, $post, $file, $item);

		return array_map(static function ($value) {
			if (!is_array($value) || array_keys($value) !== ['phone1', 'phone2', 'phone3', 'label', 'cc']) throw new \RuntimeException('A value that is not a whole phone number would be stored: ' . json_encode($value));
			return trim($value['label'] . ' ' . $value['cc'] . ' ' . $value['phone1'] . '-' . $value['phone2'] . '-' . $value['phone3']);
		}, $post);
	};
	$same = static function ($result, $expected, $what) {
		if ($result !== $expected) throw new \RuntimeException($what . ': would store ' . json_encode($result) . ', expected ' . json_encode($expected));
	};

	// The form of an empty field posts one value without any part
	$same($save([$phone()]), [], 'A field that was left empty');
	$same($save([$phone('', ' ', '-', 'Home', '30')]), [], 'A value with a label and a country code but no number');
	$same($save([$phone('210', '555', '0142'), $phone()]), ['210-555-0142'], 'An empty value after a number');
	$same($save([$phone(), $phone('210', '555', '0142')]), ['210-555-0142'], 'An empty value before a number');
	$same($save([$phone('210', '555', '0142'), $phone(), $phone('', '', '7', 'Fax'), $phone()]), ['210-555-0142', 'Fax  --7'], 'Empty values between and after numbers');

	// Numbers are stored as before
	$same($save([$phone('210', '555', '0142', 'Office', '+1')]), ['Office 1 210-555-0142'], 'A whole number');
	$same($save([$phone('2101', '5559', '01429')], ['phone1_maxlength' => 3, 'phone2_maxlength' => 3, 'phone3_maxlength' => 4]), ['210-555-0142'], 'A number longer than allowed');

	// Inside a field group every value keeps its place, also an empty one
	$same($save([$phone(), $phone('210', '555', '0142'), $phone()], ['use_ingroup' => 1]), ['--', '210-555-0142', '--'], 'Empty values inside a field group');

	echo "PASS: the phone numbers field stores no value for an empty number\n";
}
