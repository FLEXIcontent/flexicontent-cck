<?php
/**
 * Run the real onBeforeSaveField() of the address field: a posted address whose country is not among the field's
 * allowed countries is refused with a message, and an address that the item already has is not lost.
 */
namespace Joomla\CMS {
	class Factory {
		public static $messages = [];
		public static function getApplication() { return new class { public function enqueueMessage($text, $type = 'message') { Factory::$messages[] = $type . ': ' . $text; } }; }
	}
}
namespace Joomla\CMS\Language {
	class Text { public static function _($key) { return ['PLG_FLEXICONTENT_FIELDS_ADDRESSINT_COUNTRY_NOT_ALLOWED_WARNING' => 'You can not enter address from country', 'PLG_FLEXICONTENT_FIELDS_ADDRESSINT_PLEASE_USE_COUNTRIES' => 'Please use countries'][$key] ?? $key; } }
}
namespace {
	error_reporting(E_ALL);
	set_error_handler(static function ($severity, $message, $file, $line) {
		if (!(error_reporting() & $severity)) return false;
		throw new ErrorException($message, 0, $severity, $file, $line);
	});

	class flexicontent_html {
		public static function dataFilter($value, $maxlength = 0, ...$args) { $value = trim(strip_tags((string) $value)); return $maxlength ? substr($value, 0, $maxlength) : $value; }
	}
	class flexicontent_security {
		public static function safeUrl($value, ...$args) { return preg_match('~^https?://~i', (string) $value) ? (string) $value : ''; }
	}
	class FlexicontentFields {
		public static function indexFieldsByIds($fields, $item) { return []; }
	}
	class Params {
		private $data;
		public function __construct(array $data = []) { $this->data = $data; }
		public function get($key, $default = null) { return $this->data[$key] ?? $default; }
	}

	// The real helper that splits the allowed countries, and the real save method of the plugin
	$helper = file_get_contents(__DIR__ . '/../site/classes/helpers/flexiutilities.php');
	if (!preg_match('/\tstatic function paramToArray\(.*?\R\t\}\R/s', $helper, $paramToArray)) throw new RuntimeException('paramToArray() not found');
	eval('class FLEXIUtilities { ' . $paramToArray[0] . '}');

	$plugin = file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/addressint/addressint.php');
	if (!preg_match('/\tpublic function onBeforeSaveField\(.*?\R\t\}\R/s', $plugin, $method)) throw new RuntimeException('onBeforeSaveField() not found');
	eval('class address_field_under_test { public static $field_types = array("addressint"); ' . $method[0] . '}');

	$address = static function ($country, $city = 'Paris') {
		return [
			'addr_display' => '1 Test Street, ' . $city, 'addr_formatted' => '1 Test Street, ' . $city, 'addr1' => '1 Test Street', 'city' => $city, 'zip' => '10001',
			'lat' => '48.86', 'lon' => '2.34', 'url' => '', 'zoom' => '12', 'name' => '', 'state' => '', 'province' => '', 'country' => $country,
		];
	};

	/**
	 * Save the posted values with the given field settings and the addresses that the item already has.
	 * Returns 'refused' when the field refuses the save, or what would be stored: country and city of each value
	 * (NULL for a place that is kept empty inside a field group)
	 */
	$save = static function (array $params, array $post, array $storedValues = []) {
		\Joomla\CMS\Factory::$messages = [];
		$field = (object) ['id' => 51, 'name' => 'field51', 'label' => 'Office <address>', 'field_type' => 'addressint', 'parameters' => new Params($params),
			'value' => array_map('serialize', $storedValues)];
		$item  = (object) ['id' => 5, 'fields' => []];
		$file  = null;

		if ((new address_field_under_test)->onBeforeSaveField($field, $post, $file, $item) === false)
		{
			return 'refused';
		}

		$stored = [];
		foreach ($post as $i => $value)
		{
			if ($value === null) { $stored[$i] = null; continue; }
			$data = is_string($value) ? @unserialize($value, ['allowed_classes' => false]) : false;
			if (!is_array($data) || !isset($data['country'], $data['city'], $data['addr_display'])) throw new RuntimeException('A value that is not an address would be stored: ' . var_export($value, true));
			$stored[$i] = $data['country'] . ':' . $data['city'];
		}
		return $stored;
	};
	$same = static function ($result, $expected, $what) {
		if ($result !== $expected) throw new RuntimeException($what . ': got ' . json_encode($result) . ', expected ' . json_encode($expected));
	};
	$noMessage = static function ($what) {
		if (\Joomla\CMS\Factory::$messages) throw new RuntimeException($what . ': unexpected message ' . json_encode(\Joomla\CMS\Factory::$messages));
	};

	$list = ['use_country' => '1', 'ac_country_allowed_list' => 'FR,BE', 'ac_country_default' => ''];

	// Allowed countries are stored, without a message
	$same($save($list, [$address('FR')]), ['FR:Paris'], 'An address in an allowed country'); $noMessage('allowed country');
	$same($save($list, [$address('BE', 'Brussels')]), ['BE:Brussels'], 'An address in the second allowed country');
	$same($save(['ac_country_allowed_list' => ' FR , BE '] + $list, [$address('BE', 'Brussels')]), ['BE:Brussels'], 'A list with spaces');

	// A country that is not allowed: the save is refused, and the message names the field, the country and the allowed countries
	$same($save($list, [$address('US', 'New York')]), 'refused', 'An address in a country that is not allowed');
	$same(\Joomla\CMS\Factory::$messages, ['error: Office &lt;address&gt;: You can not enter address from country: US. Please use countries: FR, BE'], 'The message of a refused address');
	$same($save($list, $address('US', 'New York')), 'refused', 'A single address (not posted as a list) in a country that is not allowed');
	$same($save($list, [$address('FR'), $address('US', 'New York')]), 'refused', 'A refused address after an allowed one');
	$same($save($list, [$address('US', 'New York'), $address('FR')]), 'refused', 'A refused address before an allowed one');
	$same($save(['use_ingroup' => '1'] + $list, [$address('FR'), $address('US', 'New York')]), 'refused', 'A refused address inside a field group');
	$same($save($list, [$address('<b>X')]), 'refused', 'A country code with markup');
	if (strpos(implode('', \Joomla\CMS\Factory::$messages), '<b>') !== false) throw new RuntimeException('The country is not escaped in the message');

	// The default country is offered by the form together with the allowed ones, so it is allowed
	$same($save(['ac_country_default' => 'CA'] + $list, [$address('CA', 'Toronto')]), ['CA:Toronto'], 'An address in the default country'); $noMessage('default country');
	$same($save(['ac_country_default' => 'CA'] + $list, [$address('US', 'New York')]), 'refused', 'An address outside the list and the default country');

	// An address that the item already has, in a country that was taken off the list later, is kept when it is posted again:
	// nothing is lost, and the item can still be saved by a user who does not even see the field
	$same($save($list, [$address('US', 'New York')], [$address('US', 'New York')]), ['US:New York'], 'A stored address of a country that is no longer allowed'); $noMessage('stored address');
	$same($save($list, [$address('US', 'Boston'), $address('FR')], [$address('US', 'New York')]), ['US:Boston', 'FR:Paris'], 'An edited address that stays in its stored country');
	// ... but another country that is not allowed is still refused
	$same($save($list, [$address('US', 'New York'), $address('DE', 'Berlin')], [$address('US', 'New York')]), 'refused', 'A new address of a country that is not allowed, next to a stored one');
	if (strpos(implode('', \Joomla\CMS\Factory::$messages), ': DE.') === false) throw new RuntimeException('The message does not name the refused country');

	// Nothing to enforce: no list (a default country alone restricts nothing), no country in the value, country not used
	$same($save(['ac_country_allowed_list' => ''] + $list, [$address('US', 'New York')]), ['US:New York'], 'No allowed list');
	$same($save(['ac_country_allowed_list' => '', 'ac_country_default' => 'FR'] + $list, [$address('US', 'New York')]), ['US:New York'], 'No allowed list, only a default country');
	$same($save(['use_country' => '1'], [$address('US', 'New York')]), ['US:New York'], 'No country settings at all');
	$same($save($list, [$address('')]), [':Paris'], 'An address without country');
	$same($save(['use_country' => '0'] + $list, [$address('US', 'New York')]), ['US:New York'], 'A field that does not use the country');
	$noMessage('nothing to enforce');

	// An empty value is skipped as before, also when its country is not allowed
	$same($save($list, [['addr_display' => '', 'country' => 'FR'], $address('FR')]), ['FR:Paris'], 'An empty value');
	$same($save($list, [['addr_display' => '', 'country' => 'US'], $address('FR')]), ['FR:Paris'], 'An empty value with a country that is not allowed');
	$same($save(['use_ingroup' => '1'] + $list, [['addr_display' => '', 'country' => 'US'], $address('FR')]), [null, 'FR:Paris'], 'An empty value inside a field group keeps its place');

	// The slip that caused this: a statement that is written as a variable does nothing
	if (preg_match('/^\s*\$(continue|break|return);/m', $method[0], $slip)) throw new RuntimeException('A statement was written as a variable: ' . trim($slip[0]));

	echo "PASS: the address field refuses an address of a country that is not allowed and keeps the addresses that the item has\n";
}
