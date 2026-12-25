<?php
/** Run with php tests/flexisyspro-split.php. No system plugins or Joomla installation required. */
namespace Joomla\Registry {
	class Registry
	{
		public function __construct(private $data = []) {}
		public function get($key, $default = null) { return $this->data[$key] ?? $default; }
	}
}
namespace Joomla\String {
	class StringHelper
	{
		public static function trim($text) { return trim($text); }
		public static function strtolower($text) { return strtolower($text); }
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
namespace Joomla\CMS\Log {
	class Log
	{
		const WARNING = 16;
		public static $entries = [];
		public static function add($entry, ...$args) { self::$entries[] = $entry; }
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
		public $messages = [], $texts = [], $super = false;
		public function enqueueMessage($message, $type) { $this->messages[] = $type; $this->texts[] = $message; }
		public function getIdentity()
		{
			return new class($this->super) {
				public $id = 12;
				public function __construct(private $super) {}
				public function authorise($action) { return $this->super; }
			};
		}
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

	// A fresh Items session can have search text but no scope. Exercise the model's
	// SQL predicate, including the second batch where the excluded rows used to leak in.
	ComponentHelper::$options = new Registry();
	$searchList = new class extends FlexicontentModelItems {
		protected $_db;
		public $options = ['search' => 'Export A', 'limitstart' => 5, 'limit' => 5];
		public function __construct()
		{
			$this->_db = new class extends PDO {
				public function __construct() { parent::__construct('sqlite::memory:'); }
				public function escape($text, $extra) { return str_replace("'", "''", $text); }
			};
			$this->_db->exec('CREATE TABLE items (id INTEGER, title TEXT, introtext TEXT, fulltext TEXT)');
			$insert = $this->_db->prepare('INSERT INTO items VALUES (?, ?, ?, ?)');
			for ($id = 1; $id <= 23; $id++)
			{
				$insert->execute([$id, ($id <= 21 ? 'Export A ' : 'Other ') . $id, $id > 21 ? 'Export A' : '', '']);
			}
		}
		public function getState($key) { return $this->options[$key] ?? null; }
		public function setState($key, $value = null) { $this->options[$key] = $value; }
		public function getItems()
		{
			$where = $this->_getTextSearch();
			$sql = 'SELECT a.id FROM items AS a' . ($where ? ' WHERE ' . implode(' OR ', $where) : '')
				. ' ORDER BY a.id LIMIT ' . $this->getState('limit') . ' OFFSET ' . $this->getState('limitstart');
			return $this->_data ??= $this->_db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
		}
	};
	$check($searchList->getItems() === range(6, 10), 'The second page alone does not expose a missing search predicate');
	foreach ([null, '', 'a.title'] as $scope)
	{
		$searchList->setState('scope', $scope);
		$first = $searchList->getExportBatch(0);
		$second = $searchList->getExportBatch(count($first));
		$check($first === range(1, 20) && $second === [21], 'Export all must keep the title search for scope ' . var_export($scope, true));
	}
	$searchList->setState('scope', '_desc_');
	$check($searchList->getExportBatch(0) === [22, 23], 'An explicit description search must not use the title');
	$searchList->setState('search', '');
	$check($searchList->getExportBatch(20) === [21, 22, 23], 'Clearing the search restores the full list');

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
	$field->field_type = $field->name = 'example';
	$field->postdata = ['old'];
	$plugin = new class extends FCIndexedField {
		public static $field_types = ['example'];
		public function __construct() {}
		public function mode($field) { return $this->getAutoValue($field); }
	};
	$field->parameters = new Registry(['auto_value' => 2, 'auto_value_code' => 'return [$item->fields["source"]->postdata[0]];']);
	$plugin->onAllFieldsPostDataValidated($field, $item);
	$check($field->postdata === ['R'], 'An indexed field derives its value from another field');
	$check($plugin->mode($field) === 2, 'The form does not let the user enter a calculated value');
	$field->parameters = new Registry(['auto_value' => 2, 'auto_value_code' => 'echo "discard"; throw new Exception("secret reason");']);
	$level = ob_get_level();
	$check($plugin->onAllFieldsPostDataValidated($field, $item) === 'abort', 'Stop an invalid automatic save');
	$check(!str_contains(end(Factory::$app->texts), 'secret') && str_contains(end(Joomla\CMS\Log\Log::$entries), 'secret reason'), 'An editor does not see the reason, the log has it');
	Factory::$app->super = true;
	$plugin->onAllFieldsPostDataValidated($field, $item);
	$check(str_contains(end(Factory::$app->texts), 'secret reason'), 'A Super User sees the reason');
	$check($level === ob_get_level() && $field->postdata === ['R'], 'Restore buffers and preserve the previous value');

	// Code without a value for this item: the item is saved and the field is empty
	$field->parameters = new Registry(['auto_value' => 2, 'auto_value_code' => 'if (false) return ["x"];']);
	$check($plugin->onAllFieldsPostDataValidated($field, $item) !== 'abort' && $field->postdata === [], 'Code that returns nothing means no value');
	$field->parameters = new Registry(['import_fv_ccode_mode' => 2, 'import_fv_ccode' => 'if (false) return ["x"];']);
	$check(FlexicontentFieldValues::onImport($field, ['a'], $errors) === [], 'The import uses the same rule');

	// The sample code of every field type is recognised, also with other line ends. It is not a configuration
	$samples = 0;
	foreach (glob(__DIR__ . '/../plugins/flexicontent_fields/*/*.xml') as $file)
	{
		foreach (['auto_value_code', 'import_fv_ccode'] as $name)
		{
			foreach (simplexml_load_file($file)->xpath("//field[@name='$name']") as $xml)
			{
				foreach ([(string) $xml['default'], str_replace("\r\n", "\n", (string) $xml['default'])] as $code)
				{
					if ($code === '') continue;
					$samples++;
					$field->postdata = ['typed'];
					$field->parameters = new Registry([$name => $code, 'auto_value' => 2, 'import_fv_ccode_mode' => 2]);
					$result = $name === 'import_fv_ccode' ? FlexicontentFieldValues::onImport($field, ['typed'], $errors)
						: ($plugin->onAllFieldsPostDataValidated($field, $item) ?? $field->postdata);
					$check($result === ['typed'] && $plugin->mode($field) === 0, basename($file) . ' runs the sample code of ' . $name);
				}
			}
		}
	}
	$check($samples > 40, 'Sample code found');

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
