<?php
/**
 * The permissions field in the form of a content type, a field or an item names the asset of the record itself,
 * and the system plugin gives that name to Joomla when a rule is saved at once. Runs the real code of both.
 */
namespace Joomla\CMS\Form\Field {
	/** Joomla's permissions field: only its markup, as layouts/joomla/form/field/rules.php prints it */
	class RulesField
	{
		public $form;
		public $element;
		public $uri = '/administrator/index.php?option=com_config&amp;task=application.store&amp;format=json&amp;0123456789abcdef0123456789abcdef=1';
		protected function getInput()
		{
			return '<details><summary class="rule-notes">Notes</summary></details>' . "\n"
				. '<joomla-field-permissions class="row mb-2" data-uri="' . $this->uri . '" >' . "\n"
				. '<joomla-tab orientation="vertical" id="permissions-sliders" recall breakpoint="728">'
				. '<select data-onchange-task="permissions.apply" class="form-select novalidate" name="jform[rules][core.create][1]" id="jform_rules_core.create_1" title="x" data-uri="other"></select>'
				. '</joomla-tab></joomla-field-permissions>';
		}
		public function input() { return $this->getInput(); }
	}
}
namespace {
	set_error_handler(static function ($severity, $message, $file, $line) {
		if (!(error_reporting() & $severity)) return false;
		throw new ErrorException($message, 0, $severity, $file, $line);
	});

	define('_JEXEC', 1);
	define('FLEXI_J40GE', true);
	require __DIR__ . '/../admin/elements/fcrules.php';

	/** The form of a record: gives the value of the field 'id' */
	final class RecordForm
	{
		private $id;
		public function __construct($id) { $this->id = $id; }
		public function getValue($name, $group = null, $default = null) { if ($name !== 'id') throw new RuntimeException('Unexpected field ' . $name); return $this->id; }
	}

	// The three forms use the field, each with the asset prefix of its record, and can find its class
	$forms = array('type' => 'com_flexicontent.type', 'field' => 'com_flexicontent.field', 'item' => 'com_content.article');
	$elements = array();
	foreach ($forms as $form => $prefix)
	{
		$xml   = simplexml_load_file(__DIR__ . '/../admin/models/forms/' . $form . '.xml');
		$rules = $xml->xpath('//field[@name="rules"]');
		if (count($rules) !== 1) throw new RuntimeException($form . '.xml: expected one rules field');
		if ((string) $rules[0]['type'] !== 'fcrules' || (string) $rules[0]['record_asset'] !== $prefix) throw new RuntimeException($form . '.xml: the rules field does not name the asset ' . $prefix);
		if ((string) $rules[0]['addfieldpath'] !== '/administrator/components/com_flexicontent/elements') throw new RuntimeException($form . '.xml: the rules field does not say where its class is');
		if ((string) $rules[0]['filter'] !== 'rules' || (string) $rules[0]['component'] !== 'com_flexicontent') throw new RuntimeException($form . '.xml: other attributes of the rules field changed');
		$elements[$form] = $rules[0];
	}

	// The system plugin: the name given by the form wins over the name that Joomla's script made from the URL
	$source = file_get_contents(__DIR__ . '/../plugins/system/flexisystem/flexisystem.php');
	if (!preg_match('/\tpublic static function getRecordAssetName\(\$name, \$named = \'\'\)\R\t\{.*?\R\t\}\R/s', $source, $method)) throw new RuntimeException('Missing getRecordAssetName()');
	if (!preg_match('/\t\tif \(FLEXI_J40GE && \$task === \'application\.store\'[^\r\n]*\R\t\t\{.*?\R\t\t\}\R/s', $source, $block)) throw new RuntimeException('Missing the application.store block');
	eval('class RecordAssetProbe {' . $method[0] . ' public static function run($app, $task) {' . $block[0] . '} }');

	final class StoreBody
	{
		public $data;
		public function __construct(array $data) { $this->data = $data; }
		public function get($name, $default = null, $filter = 'cmd') { return $this->data[$name] ?? $default; }
		public function set($name, $value) { $this->data[$name] = $value; }
	}
	final class StoreInput
	{
		public $json;
		private $query;
		public function __construct(array $query, array $json) { $this->query = $query; $this->json = new StoreBody($json); }
		public function get($name, $default = null, $filter = 'cmd')
		{
			if (!isset($this->query[$name])) return $default;
			// Joomla's 'cmd' filter
			return $filter === 'cmd' ? ltrim((string) preg_replace('/[^A-Z0-9_\.-]/i', '', (string) $this->query[$name]), '.') : $this->query[$name];
		}
	}

	/** Send a changed rule as Joomla's script does: to the URL of the field, with the asset name that the script made */
	$store = static function ($html, $comp) {
		if (!preg_match('/<joomla-field-permissions [^>]*data-uri="([^"]*)"/', $html, $uri)) throw new RuntimeException('No permissions field in the markup');
		parse_str((string) parse_url(html_entity_decode($uri[1]), PHP_URL_QUERY), $query);
		if (($query['option'] ?? '') !== 'com_config' || ($query['task'] ?? '') !== 'application.store' || ($query['format'] ?? '') !== 'json' || ($query['0123456789abcdef0123456789abcdef'] ?? '') !== '1') throw new RuntimeException('The URL of the field lost a parameter: ' . $uri[1]);
		$app = (object) array('input' => new StoreInput($query, array('comp' => $comp, 'action' => 'core.create', 'rule' => '2', 'value' => '1', 'title' => '')));
		RecordAssetProbe::run($app, 'application.store');
		if ($app->input->json->data !== array('comp' => $app->input->json->data['comp'], 'action' => 'core.create', 'rule' => '2', 'value' => '1', 'title' => '')) throw new RuntimeException('Other posted values changed');
		return $app->input->json->data['comp'];
	};

	$render = static function ($form, $id) use ($elements) {
		$field = new JFormFieldFcrules;
		$field->form = new RecordForm($id);
		$field->element = $elements[$form];
		return $field->input();
	};

	// What Joomla's script posts, by the URL that shows the form: no 'view', the toolbar button Edit, the link of the manager
	$posted = array(
		'type'  => array('not', 'com_flexicontent.types.false', 'com_flexicontent.type.8'),
		'field' => array('not', 'com_flexicontent.fields.false', 'com_flexicontent.field.63'),
		'item'  => array('not', 'com_flexicontent.items.false', 'com_flexicontent.item.172'),
	);
	$ids = array('type' => 8, 'field' => 63, 'item' => 172);

	foreach ($forms as $form => $prefix)
	{
		$html = $render($form, (string) $ids[$form]);
		if (substr_count($html, 'fcasset=') !== 1 || strpos($html, '=1&amp;fcasset=' . $prefix . '.' . $ids[$form] . '" >') === false) throw new RuntimeException($form . ': the asset is not in the URL of the field: ' . $html);
		if (str_replace('&amp;fcasset=' . $prefix . '.' . $ids[$form], '', $html) !== (new \Joomla\CMS\Form\Field\RulesField)->input()) throw new RuntimeException($form . ': the markup of the field changed');

		foreach ($posted[$form] as $comp)
		{
			$stored = $store($html, $comp);
			if ($stored !== $prefix . '.' . $ids[$form]) throw new RuntimeException($form . ' form, posted ' . $comp . ': the rule would be stored in ' . $stored);
		}

		// A new record has no asset: the name ends in '.false', for which Joomla stores nothing
		foreach (array(0, null, '') as $new)
		{
			$stored = $store($render($form, $new), 'not');
			if ($stored !== $prefix . '.false') throw new RuntimeException('new ' . $form . ': the rule would be stored in ' . $stored);
		}
	}

	// Only the asset of a type, a field or an article can be named in the URL
	foreach (array('root.1', 'com_flexicontent', 'com_content', 'com_users', 'com_content.category.22', 'com_flexicontent.type.0', 'com_flexicontent.type.08', 'com_flexicontent.type.8.1', 'com_flexicontent.type.8x', 'com_flexicontent.type', 'com_flexicontent.item.172', 'com_flexicontent.category.22', 'com_content.article.', 'xcom_content.article.5', "com_content.article.5\n", 'com_modules.module.5', '') as $named)
	{
		foreach (array('not', 'com_flexicontent.type.8', 'com_content.article.172') as $comp)
		{
			if (RecordAssetProbe::getRecordAssetName($comp, $named) !== $comp) throw new RuntimeException('The URL could name the asset ' . var_export($named, true));
		}
	}
	if (RecordAssetProbe::getRecordAssetName('com_flexicontent.category.22', 'com_modules.module.5') !== 'com_content.category.22') throw new RuntimeException('The category form changed');
	if (RecordAssetProbe::getRecordAssetName('com_flexicontent.category.22') !== 'com_content.category.22') throw new RuntimeException('The category form changed');

	// A URL without a query string, another element with a data-uri, markup without the field
	if (JFormFieldFcrules::addRecordAsset('<joomla-field-permissions data-uri="/component/config" >', 'com_flexicontent.type.8') !== '<joomla-field-permissions data-uri="/component/config?fcasset=com_flexicontent.type.8" >') throw new RuntimeException('A URL without a query string is not handled');
	foreach (array('<div data-uri="x?y=1"></div>', '', '<joomla-field-permissions class="row">') as $other)
	{
		if (JFormFieldFcrules::addRecordAsset($other, 'com_flexicontent.type.8') !== $other) throw new RuntimeException('Other markup changed: ' . $other);
	}
	foreach (array('', 'x', 'com_flexicontent.type.8"><script>', 'a.b&c') as $bad)
	{
		$html = (new \Joomla\CMS\Form\Field\RulesField)->input();
		if (JFormFieldFcrules::addRecordAsset($html, $bad) !== $html) throw new RuntimeException('An odd asset name reached the markup: ' . $bad);
	}

	echo "PASS: the type, field and item forms name the asset of their record for a rule that is saved at once\n";
}
