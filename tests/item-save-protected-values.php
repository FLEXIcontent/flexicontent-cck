<?php
/**
 * Run the items controller's real _removeProtectedValues(): posted values of properties that the item form shows
 * disabled to the user are removed before validation, and the ones that differ from the stored value are named.
 */
set_error_handler(static function ($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

$source = file_get_contents(__DIR__ . '/../admin/controllers/items.php');
$start  = strpos($source, 'protected function _removeProtectedValues(');
if ($start === false) throw new RuntimeException('Missing _removeProtectedValues()');
$method = ''; $depth = 0; $opened = false;
foreach (token_get_all('<?php ' . substr($source, $start)) as $token)
{
	if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
	$method .= is_array($token) ? $token[1] : $token;
	if ($token === '{') { $depth++; $opened = true; }
	if ($token === '}' && --$depth === 0 && $opened) break;
}
eval('class ProtectedValuesProbe { ' . str_replace('protected function', 'public function', $method) . ' }');

// The save task uses it for an existing item, before Joomla validates the form, and shows one message
$save = substr($source, strpos($source, 'public function save()'), strpos($source, 'protected function _afterModelValidation(') - strpos($source, 'public function save()'));
$call = strpos($save, '$refused_props = $isnew ? array() : $this->_removeProtectedValues($form, $data, $record);');
if ($call === false || $call > strpos($save, '$validated_data = $model->validate($form, $data);')) throw new RuntimeException('save() does not remove the protected values of an existing item before validation');
if (substr_count($save, "'FLEXI_NOT_ALLOWED_TO_CHANGE_PROPERTIES'") !== 1 || !preg_match('/if \(\$refused_props\)\R\t\t\{.*?enqueueMessage\(.*?FLEXI_NOT_ALLOWED_TO_CHANGE_PROPERTIES.*?\R\t\t\}\R/s', $save)) throw new RuntimeException('save() does not show one message for the refused changes');
$language = file_get_contents(__DIR__ . '/../admin/language/en-GB/en-GB.com_flexicontent.ini');
if (!preg_match('/^FLEXI_NOT_ALLOWED_TO_CHANGE_PROPERTIES="[^"\r\n]*%s[^"\r\n]*"\r?$/m', $language)) throw new RuntimeException('Missing language string FLEXI_NOT_ALLOWED_TO_CHANGE_PROPERTIES');

/** The item form: only the two field attributes that are read */
final class ProtectedValuesForm
{
	private $disabled;
	public function __construct(array $disabled) { $this->disabled = $disabled; }
	public function getFieldAttribute($name, $attribute, $default = null)
	{
		if ($attribute === 'disabled') return in_array($name, $this->disabled, true) ? 'true' : $default;
		if ($attribute === 'label') return 'LABEL_' . strtoupper($name);
		throw new RuntimeException('Unexpected attribute ' . $attribute);
	}
}

// The form of an owner who may edit the item but not publish it (see ParentClassItem::getForm())
$owner  = array('state', 'access', 'publish_up', 'publish_down', 'featured', 'ordering', 'created', 'created_by', 'created_by_alias', 'rules');
$stored = array('state' => 1, 'access' => 1, 'publish_up' => '2026-11-29 05:12:48', 'publish_down' => null, 'featured' => 0, 'created' => '2026-11-28 23:34:50', 'created_by' => 900002, 'created_by_alias' => '');

$run = static function (array $posted, ?array $disabled = null, ?array $record = null) use ($owner, $stored) {
	$data = $posted + array('id' => 179, 'title' => 'Title', 'vstate' => 1);
	$refused = (new ProtectedValuesProbe)->_removeProtectedValues(new ProtectedValuesForm($disabled ?? $owner), $data, (object) ($record ?? $stored));
	return array($refused, $data);
};
$rest = array('id' => 179, 'title' => 'Title', 'vstate' => 1);

$cases = array(
	// The owner's own form: it posts the stored state in a hidden input, and no other protected property
	'own form'                    => array(array('state' => '1'), array()),
	'nothing protected is posted' => array(array(), array()),
	// A changed form
	'state'                       => array(array('state' => '0'), array('LABEL_STATE')),
	'state, not a number'         => array(array('state' => 'x'), array('LABEL_STATE')),
	'state, an array'             => array(array('state' => array('1')), array('LABEL_STATE')),
	'access'                      => array(array('state' => '1', 'access' => '3'), array('LABEL_ACCESS')),
	'publish up'                  => array(array('state' => '1', 'publish_up' => '2030-01-01 00:00:00'), array('LABEL_PUBLISH_UP')),
	'publish down'                => array(array('state' => '1', 'publish_down' => '2030-12-31 00:00:00'), array('LABEL_PUBLISH_DOWN')),
	'featured'                    => array(array('featured' => '1'), array('LABEL_FEATURED')),
	'owner and creation date'     => array(array('created_by' => '900001', 'created' => '2020-01-01 00:00:00', 'created_by_alias' => 'Someone'), array('LABEL_CREATED', 'LABEL_CREATED_BY', 'LABEL_CREATED_BY_ALIAS')),
	'all, in the form order'      => array(array('publish_down' => '2030-12-31', 'access' => 3, 'state' => -2, 'publish_up' => '2030-01-01'), array('LABEL_STATE', 'LABEL_ACCESS', 'LABEL_PUBLISH_UP', 'LABEL_PUBLISH_DOWN')),
	// The stored values, posted by a form that enabled the inputs: nothing to say
	'unchanged values'            => array(array('state' => ' 1 ', 'access' => '1', 'publish_up' => '2026-11-29 05:12:48', 'publish_down' => '', 'featured' => '0', 'created' => '2026-11-28 23:34:50', 'created_by' => '900002', 'created_by_alias' => ''), array()),
	'no end date as null date'    => array(array('publish_down' => '0000-00-00 00:00:00'), array()),
	'no end date as text'         => array(array('publish_down' => 'Never'), array()),
);
foreach ($cases as $name => [$posted, $expected])
{
	[$refused, $data] = $run($posted);
	if ($refused !== $expected) throw new RuntimeException($name . ': refused ' . json_encode($refused) . ', expected ' . json_encode($expected));
	// A protected value never reaches the validation: Joomla throws an exception for a posted value of a disabled date field
	if ($data !== $rest) throw new RuntimeException($name . ': data left for validation ' . json_encode($data));
}

// A stored end date is compared as a date
[$refused] = $run(array('publish_down' => '2030-12-31 00:00:00'), null, array('publish_down' => '2030-12-31 00:00:00') + $stored);
if ($refused !== array()) throw new RuntimeException('An unchanged end date was refused: ' . json_encode($refused));
[$refused] = $run(array('publish_down' => ''), null, array('publish_down' => '2030-12-31 00:00:00') + $stored);
if ($refused !== array('LABEL_PUBLISH_DOWN')) throw new RuntimeException('A removed end date was not named: ' . json_encode($refused));

// A user who may change the properties (nothing is disabled in the form): the posted values are left for the model
$posted = array('state' => '0', 'access' => '3', 'publish_up' => '2030-01-01 00:00:00', 'publish_down' => '2030-12-31 00:00:00', 'featured' => '1');
[$refused, $data] = $run($posted, array());
if ($refused !== array() || $data !== $posted + $rest) throw new RuntimeException('Values of a user who may change them were touched: ' . json_encode(array($refused, $data)));

// A user who may publish but not change the access level: only the access is protected
[$refused, $data] = $run($posted, array('access', 'rules'));
if ($refused !== array('LABEL_ACCESS') || $data !== array('state' => '0', 'publish_up' => '2030-01-01 00:00:00', 'publish_down' => '2030-12-31 00:00:00', 'featured' => '1') + $rest) throw new RuntimeException('Only the access should be protected: ' . json_encode(array($refused, $data)));

echo "PASS: posted values of properties that the item form shows disabled are removed, and changed ones are named\n";
