<?php
/** Run the system plugin's real code that names the asset for a rule saved at once by Joomla's permissions field. */
set_error_handler(static function ($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

$source = file_get_contents(__DIR__ . '/../plugins/system/flexisystem/flexisystem.php');
if (!preg_match('/\tpublic static function getRecordAssetName\(\$name, \$named = \'\'\)\R\t\{.*?\R\t\}\R/s', $source, $method)) throw new RuntimeException('Missing getRecordAssetName()');
if (!preg_match('/\t\tif \(FLEXI_J40GE && \$task === \'application\.store\'[^\r\n]*\R\t\t\{.*?\R\t\t\}\R/s', $source, $block)) throw new RuntimeException('Missing the application.store block');

define('FLEXI_J40GE', true);
eval('class PermissionsAssetProbe {' . $method[0] . ' public static function run($app, $task) {' . $block[0] . '} }');

/** The JSON body of the request, as Joomla's input object gives it */
final class JsonBody
{
	public $reads = 0;
	public $data;
	public function __construct(array $data) { $this->data = $data; }
	public function get($name, $default = null, $filter = 'cmd') { $this->reads++; return $this->data[$name] ?? $default; }
	public function set($name, $value) { $this->data[$name] = $value; }
}

final class RequestInput
{
	public $json;
	private $query;
	public function __construct(array $query, array $json) { $this->query = $query; $this->json = new JsonBody($json); }
	public function get($name, $default = null, $filter = 'cmd') { return $this->query[$name] ?? $default; }
}

$store = static function ($comp, $task = 'application.store', $option = 'com_config') {
	$app = (object) ['input' => new RequestInput(['option' => $option, 'task' => $task], ['comp' => $comp, 'action' => 'core.edit.own', 'rule' => '2', 'value' => '1', 'title' => 'Estate'])];
	PermissionsAssetProbe::run($app, $task);
	return $app->input->json;
};

// The category form of FLEXIcontent: the rule belongs to the asset of the com_content category
foreach ([1, 22, 1305] as $id)
{
	$posted = $store('com_flexicontent.category.' . $id);
	if ($posted->data['comp'] !== 'com_content.category.' . $id) throw new RuntimeException('The rule of category ' . $id . ' would be stored in ' . $posted->data['comp']);
	if ($posted->data !== ['comp' => 'com_content.category.' . $id, 'action' => 'core.edit.own', 'rule' => '2', 'value' => '1', 'title' => 'Estate']) throw new RuntimeException('Other posted values changed');
}

// Every other asset keeps the posted name: FLEXIcontent's own records, Joomla's records, a new record, odd names
$same = [
	'com_flexicontent', 'com_flexicontent.field.5', 'com_flexicontent.type.2', 'com_content', 'com_content.category.22', 'com_content.article.22',
	'root.1', '', 'com_flexicontent.category.false', 'com_flexicontent.category.0', 'com_flexicontent.category.022', 'com_flexicontent.category.22.1',
	'com_flexicontent.category.22x', 'xcom_flexicontent.category.22', 'com_flexicontent.category.', 'com_flexicontentXcategoryX22', "com_flexicontent.category.22\n",
];
foreach ($same as $name)
{
	if ($store($name)->data['comp'] !== $name) throw new RuntimeException('Asset name changed: ' . var_export($name, true));
}

// Any other request is left alone, its body is not even read
foreach ([['application.save', 'com_config'], ['application.store', 'com_flexicontent'], ['category.save', 'com_flexicontent'], ['', 'com_config']] as [$task, $option])
{
	$posted = $store('com_flexicontent.category.22', $task, $option);
	if ($posted->reads || $posted->data['comp'] !== 'com_flexicontent.category.22') throw new RuntimeException('Request ' . $option . ' / ' . $task . ' was changed');
}

echo "PASS: a rule saved at once in the category form goes to the category's com_content asset\n";
