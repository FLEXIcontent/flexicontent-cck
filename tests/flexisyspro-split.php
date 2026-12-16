<?php
/** Run with php tests/flexisyspro-split.php. No system plugins or Joomla installation required. */
namespace Joomla\Registry {
	class Registry
	{
		public function __construct(private $data = []) {}
		public function get($key, $default = null) { return $this->data[$key] ?? $default; }
	}
}
namespace Joomla\CMS\Plugin { class CMSPlugin {} }
namespace Joomla\CMS\MVC\Model { class ListModel {} }
namespace Joomla\CMS\Component {
	class ComponentHelper
	{
		public static $options;
		public static function getParams($name) { return self::$options; }
	}
}
namespace Joomla\CMS\Language {
	class Text
	{
		public static function _($key) { return $key; }
		public static function sprintf($key, ...$args) { return $key; }
	}
}
namespace Joomla\CMS {
	class Factory
	{
		public static $app;
		public static function getApplication() { return self::$app; }
	}
}
namespace {
	use Joomla\CMS\Component\ComponentHelper;
	use Joomla\CMS\Factory;
	use Joomla\Registry\Registry;

	define('_JEXEC', 1);
	define('DS', DIRECTORY_SEPARATOR);
	define('JPATH_ADMINISTRATOR', __DIR__ . '/../admin');
	class FlexicontentControllerBaseAdmin {}

	require __DIR__ . '/../admin/controllers/items.php';
	require __DIR__ . '/../admin/models/items.php';
	require __DIR__ . '/../admin/helpers/fcfield/parentfield.php';
	require __DIR__ . '/../admin/helpers/fcfield/indexedfield.php';
	require __DIR__ . '/../admin/helpers/fieldvalues.php';
	require __DIR__ . '/../admin/helpers/expirymail.php';
	require __DIR__ . '/../site/classes/helpers/security.php';

	$count = 0;
	$check = static function ($ok, $description) use (&$count) {
		if (!$ok) throw new RuntimeException($description);
		$count++;
	};
	Factory::$app = new class {
		public $messages = [];
		public function enqueueMessage($message, $type) { $this->messages[] = $type; }
		public function getIdentity() { return (object) ['id' => 12]; }
		public function isClient($client) { return $client === 'administrator'; }
	};

	// Exercise list pagination with the model's real cached data property.
	$list = new class extends FlexicontentModelItems {
		public $options = ['filter_type' => 3, 'limitstart' => 40, 'filter_order_Dir' => 'DESC'];
		public function __construct() {}
		public function setState($key, $value = null) { $this->options[$key] = $value; }
		public function getItems()
		{
			return $this->_data ??= array_slice(range(45, 1), $this->options['limitstart'], $this->options['limit']);
		}
	};
	$ids = [];
	for ($page = 0; $page < 4; $page++)
	{
		$batch = $list->getExportBatch(count($ids));
		$ids = array_merge($ids, $batch);
	}
	$check($ids === range(45, 1) && !$batch, 'Three batches and an empty page, without duplicates');
	$check($list->options['filter_type'] === 3 && $list->options['filter_order_Dir'] === 'DESC', 'Keep list state');

	$params = ['import_fv_remap_mode' => 1, 'import_fv_remap' => 'red::r%% 0::zero%% blue::b%%',
		'import_fv_ccode_mode' => 2, 'import_fv_ccode' => '<?php return array_map("strtoupper", $values); ?>'];
	$field = (object) ['label' => 'Colour', 'parameters' => new Registry($params)];
	$errors = [];
	$values = FlexicontentFieldValues::onImport($field, ['red', '0', 'other', 'blue'], $errors);
	$check($values === ['R', 'ZERO', 'OTHER', 'B'] && !$errors, 'Run mapping before custom PHP, preserving unknown values');
	$field->parameters = new Registry(['import_fv_ccode_mode' => 0, 'import_fv_ccode' => 'return [];']);
	$check(FlexicontentFieldValues::onImport($field, ['plain'], $errors) === ['plain'], 'Disabled code is inert');

	$editor = new class { public function authorise($permission) { return false; } };
	foreach (['import_fv_ccode', 'auto_value_code'] as $code)
	{
		$mode = $code === 'auto_value_code' ? 'auto_value' : 'import_fv_ccode_mode';
		try
		{
			flexicontent_security::assertTrustedConfigurationChange([], [$mode => 2, $code => 'return [];'], $editor);
			throw new LogicException('An editor enabled executable configuration');
		}
		catch (RuntimeException $e) { $check($e->getCode() === 403, 'Only Super Users configure PHP'); }
	}

	$item = (object) ['fields' => ['source' => (object) ['postdata' => $values]]];
	$field->field_type = 'example';
	$field->postdata = ['old'];
	$plugin = new class extends FCIndexedField {
		public static $field_types = ['example'];
		public function __construct() {}
	};
	$field->parameters = new Registry(['auto_value' => 2, 'auto_value_code' => 'return [$item->fields["source"]->postdata[0]];']);
	$plugin->onAllFieldsPostDataValidated($field, $item);
	$check($field->postdata === ['R'], 'An indexed field derives its value from another field');
	$field->parameters = new Registry(['auto_value' => 2, 'auto_value_code' => 'echo "discard"; throw new Exception;']);
	$level = ob_get_level();
	$check($plugin->onAllFieldsPostDataValidated($field, $item) === 'abort', 'Stop an invalid automatic save');
	$check($level === ob_get_level() && $field->postdata === ['R'], 'Restore buffers and preserve the previous value');

	$options = simplexml_load_file(__DIR__ . '/../admin/config.xml');
	foreach (['enable_collaboration_email', 'expiration_notifications'] as $name)
	{
		$fields = $options->xpath("//field[@name='$name']");
		$check(count($fields) === 1 && (string) $fields[0]['default'] === '0', $name . ' defaults off');
	}
	ComponentHelper::$options = new Registry(['expiration_notifications' => 1]);
	$controller = (new ReflectionClass(FlexicontentControllerItems::class))->newInstanceWithoutConstructor();
	try
	{
		$controller->collaborate();
		throw new LogicException('Disabled email endpoint opened');
	}
	catch (RuntimeException $e) { $check($e->getCode() === 403, 'Expiry mail never grants collaboration'); }
	$check(FlexicontentExpiryMail::dispatch(new Registry(['enable_collaboration_email' => 1])) === false,
		'Collaboration never starts expiry mail');
	$manifest = simplexml_load_file(__DIR__ . '/../plugins/system/flexisyspro/flexisyspro.xml');
	$check(array_map('strval', $manifest->xpath('//field/@name')) ===
		['replace_fields', 'replace_items', 'replace_links', 'debug_replacements'], 'Shortcode-only plugin settings');

	echo "$count split checks passed\n";
}
