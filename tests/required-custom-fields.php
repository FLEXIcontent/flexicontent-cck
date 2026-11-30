<?php
/**
 * A required custom field that the item form leaves empty must refuse the save on the server.
 * Runs the model's real check and the real onBeforeSaveField() of some field types, with stubs for the rest.
 */
namespace Joomla\CMS {
	class Factory {
		public static $messages = [];
		public static function getApplication() {
			return new class {
				public $input;
				public function __construct() { $this->input = $this; }
				public function get($key, $default = null, $type = null) { return $default; }
				public function enqueueMessage($message, $type = 'message') { Factory::$messages[] = [$type, $message]; }
			};
		}
	}
}
namespace Joomla\CMS\Language {
	class Text {
		public static function _($key) { return $key; }
		public static function sprintf($key, ...$args) { return $key . ': ' . implode(', ', $args); }
	}
}
namespace {
	error_reporting(E_ALL);
	set_error_handler(static function ($severity, $message, $file, $line) {
		if (!(error_reporting() & $severity)) return false;
		throw new \ErrorException($message, 0, $severity, $file, $line);
	});
	define('_JEXEC', 1);
	define('JPATH_ADMINISTRATOR', __DIR__ . '/no-such-folder');

	$check = static function ($condition, $message) { if (!$condition) throw new \RuntimeException($message); };


	/**
	 * 1. The model: its type list, its two helper methods and the check inside saveFields()
	 */

	$model = file_get_contents(__DIR__ . '/../admin/models/parentclassitem.php');

	if (!preg_match('/protected static \$requiredCheckTypes = array\(.*?\);/s', $model, $types)) throw new \RuntimeException('Missing list of field types that are checked');
	if (!preg_match('/\tprotected function isRequiredFieldEmpty\(\$field\)\R\t\{.*?\R\t\}\R/s', $model, $isEmpty)) throw new \RuntimeException('Missing isRequiredFieldEmpty()');
	if (!preg_match('/\tprotected function hasFieldValue\(\$values\)\R\t\{.*?\R\t\}\R/s', $model, $hasValue)) throw new \RuntimeException('Missing hasFieldValue()');
	if (!preg_match('/\t\t\$this->missingRequiredFields = array\(\);\R.*?\R\t\t\}\R/s', $model, $block)) throw new \RuntimeException('Missing required fields check in saveFields()');

	// The check must see the values as they will be stored: after both field events, and before anything is written
	$at = strpos($model, $block[0]);
	$check($at > strpos($model, "'onAllFieldsPostDataValidated', array( &\$field, &\$item )"), 'The check runs before the field values are final');
	$check($at < strpos($model, 'Clean-up per field search-index TABLES'), 'The check runs after field data started to be written');
	$check(strpos($model, "\$kept_dbvals[\$field->name] = true;") < $at, 'Fields that keep their stored value are not recorded');

	eval('class RequiredFieldsModel {
		public $checkRequiredFields = false;
		public $missingRequiredFields = array();
		' . $types[0] . $isEmpty[0] . $hasValue[0] . '
		public function types() { return static::$requiredCheckTypes; }
		public function isEmpty($field) { return $this->isRequiredFieldEmpty($field); }
		public function run($fields, $kept_dbvals, $isNew, $old_item, $item) {
			$app = \Joomla\CMS\Factory::getApplication();
			' . $block[0] . '
			return "saved";
		}
	}');

	class Params {
		public function __construct(private array $data = []) {}
		public function get($key, $default = null) { return $this->data[$key] ?? $default; }
	}

	$field = static function ($type, array $params, $postdata, $name = 'f', $iscore = 0) {
		return (object) ['name' => $name, 'label' => 'Label of ' . $name, 'field_type' => $type, 'iscore' => $iscore, 'parameters' => new Params($params), 'postdata' => $postdata];
	};
	$m = new RequiredFieldsModel();

	// Empty and not empty values
	foreach ([[], [''], ['  '], [null], [[]], [['phone1' => '', 'phone2' => '', 'phone3' => '']], [[], []]] as $empty)
	{
		$check($m->isEmpty($field('text', ['required' => '1'], $empty)), 'Not seen as empty: ' . json_encode($empty));
	}
	foreach ([['a'], ['0'], [0], ['', 'b'], [['x']], [['phone1' => '', 'phone2' => '5', 'phone3' => '']], ['a:1:{s:4:"addr";s:5:"a@b.c";}']] as $filled)
	{
		$check(!$m->isEmpty($field('text', ['required' => '1'], $filled)), 'Seen as empty: ' . json_encode($filled));
	}

	// Not required, and every case that must never refuse a save
	$check(!$m->isEmpty($field('text', [], [])), 'A field that is not required was refused');
	$check(!$m->isEmpty($field('text', ['required' => '0'], [])), 'A field with required = 0 was refused');
	$check(!$m->isEmpty($field('title', ['required' => '1'], [], 'title', 1)), 'A core field was checked');
	foreach (['use_ingroup' => '1', 'showon' => 'other:1', 'cascade_after' => '18', 'auto_value' => '1'] as $param => $value)
	{
		$check(!$m->isEmpty($field('select', ['required' => '1', $param => $value], [])), 'A field with ' . $param . ' was refused');
	}
	$check(!$m->isEmpty($field('date', ['required' => '1', 'date_source' => '3'], [])), 'An automatic date (timestamp) was refused');
	$check(!$m->isEmpty($field('date', ['required' => '1', 'date_source' => '1'], [])), 'An automatic date (publish up) was refused');
	$check($m->isEmpty($field('date', ['required' => '1', 'date_source' => '0'], [])), 'An empty required date was accepted');

	// Types that can not be judged from their values are left alone, also unknown (3rd party) types
	foreach (['image', 'file', 'mediafile', 'relation', 'relation_reverse', 'addressint', 'subform', 'fieldgroup', 'jprofile', 'linkslist', 'account_via_submit', 'coreprops', 'some_3rd_party_type'] as $type)
	{
		$check(!in_array($type, $m->types(), true) && !$m->isEmpty($field($type, ['required' => '1'], [])), 'Type ' . $type . ' must not be checked');
	}
	foreach ($m->types() as $type)
	{
		$check($m->isEmpty($field($type, ['required' => '1'], [])), 'Empty required ' . $type . ' was accepted');
	}

	// The check inside saveFields()
	$fields = [
		'a' => $field('text', ['required' => '1'], [], 'a'),
		'b' => $field('radio', ['required' => '1'], ['x'], 'b'),
		'c' => $field('email', ['required' => '1'], [], 'c'),
		'd' => $field('text', [], [], 'd'),
	];
	$same = (object) ['type_id' => 2];
	$other = (object) ['type_id' => '3'];
	$run = static function ($enabled, $kept, $isNew, $old, $new) use ($m, $fields) {
		\Joomla\CMS\Factory::$messages = [];
		$m->checkRequiredFields = $enabled;
		return $m->run($fields, $kept, $isNew, $old, $new);
	};

	$check($run(false, [], false, $same, $same) === 'saved' && !$m->missingRequiredFields, 'Saves that do not come from the item form (import, batch, ...) must not be checked');
	$check(\Joomla\CMS\Factory::$messages === [], 'A message was added for a save that is not checked');

	$check($run(true, [], false, $same, (object) ['type_id' => '2']) === 'abort', 'An item form with empty required fields was saved');
	$check($m->missingRequiredFields === ['Label of a', 'Label of c'], 'Wrong list of empty required fields: ' . json_encode($m->missingRequiredFields));
	$check(\Joomla\CMS\Factory::$messages === [['error', 'JLIB_FORM_VALIDATE_FIELD_REQUIRED: Label of a'], ['error', 'JLIB_FORM_VALIDATE_FIELD_REQUIRED: Label of c']], 'Each empty field must be named in an error message');

	$check($run(true, [], true, (object) ['type_id' => 0], $same) === 'abort', 'A new item with empty required fields was saved');
	$check($run(true, ['a' => true, 'c' => true], false, $same, $same) === 'saved', 'Hidden or not editable fields (stored value kept) must not be checked');
	$check($run(true, ['a' => true], false, $same, $same) === 'abort' && $m->missingRequiredFields === ['Label of c'], 'Only the field that keeps its stored value must be skipped');
	$check($run(true, [], false, $same, $other) === 'saved' && !$m->missingRequiredFields, 'A type change must not be checked, the form had the fields of the old type');

	$fields['a']->postdata = ['v'];
	$fields['c']->postdata = ['a:2:{s:4:"addr";s:5:"a@b.c";s:4:"text";s:0:"";}'];
	$check($run(true, [], false, $same, $same) === 'saved' && !$m->missingRequiredFields, 'A form with all required fields filled was refused');


	/**
	 * 2. The controller turns the check on for the item form only, and shows the form again
	 */

	$controller = file_get_contents(__DIR__ . '/../admin/controllers/items.php');
	$check(substr_count($controller, '$model->checkRequiredFields = true;') === 1, 'The check must be turned on in one place only');
	$save = strpos($controller, "\tpublic function save()");
	$edit = strpos($controller, "\tpublic function edit()");
	$on = strpos($controller, '$model->checkRequiredFields = true;');
	$check($save < $on && $on < $edit && $on < strpos($controller, ': $model->store($validated_data);'), 'The check is not turned on by the save task before storing');
	$check(preg_match('/\$backToForm = !empty\(\$model->missingRequiredFields\)[^;]*;.*?if \(\$backToForm\)\s*\{\s*\$this->setRedirect\(\$this->refererURL\);/s', $controller) === 1, 'The form is not shown again after the refusal');
	$check(strpos($model, 'checkRequiredFields = true') === false, 'The model must not turn the check on by itself');


	/**
	 * 3. Real field plugins: what onBeforeSaveField() leaves for an empty and for a filled form input
	 */

	class FCField {
		public function unserialize_array($value, ...$args) { return @unserialize($value, ['allowed_classes' => false]); }
	}
	class flexicontent_html {
		public static function dataFilter($value, ...$args) { return trim(strip_tags((string) $value)); }
	}
	class flexicontent_security {
		public static function safeUrl($value, ...$args) { return preg_match('~^(https?:)?//~i', (string) $value) ? (string) $value : ''; }
	}
	class FlexicontentFields {
		public static function indexedField_getElements($field, $item, $extra_props) { return ['g' => (object) ['value' => 'g'], 'pg' => (object) ['value' => 'pg']]; }
	}
	$plugins = __DIR__ . '/../plugins/flexicontent_fields/';
	require __DIR__ . '/../admin/helpers/fcfield/indexedfield.php';
	foreach (['text', 'textarea', 'color', 'phonenumbers', 'termlist', 'sharedmedia', 'radio', 'checkbox', 'select', 'selectmultiple'] as $type) require $plugins . $type . '/' . $type . '.php';

	$saved = static function ($type, $post) use ($field) {
		$class = 'plgFlexicontent_fields' . $type;
		$class::$field_types = [$type];
		$plugin = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
		$f = $field($type, ['required' => '1'], null);
		$file = null;
		$item = (object) ['id' => 5];
		if ($plugin->onBeforeSaveField($f, $post, $file, $item) === false) throw new \RuntimeException($type . ' aborted the save');
		$f->postdata = is_array($post) ? $post : (strlen((string) $post) ? [$post] : []);
		return $f;
	};

	// [type, what the form posts when left empty (already forced to an array by saveFields), what it posts when filled]
	$cases = [
		['text', [''], ['US']],
		['text', ['   '], [' 0 ']],
		['text', [], ['a', '']],
		['textarea', [''], ['<p>text</p>']],
		['phonenumbers', [['label' => '', 'cc' => '', 'phone1' => '', 'phone2' => '', 'phone3' => '']], [['label' => '', 'cc' => '', 'phone1' => '210', 'phone2' => '', 'phone3' => '']]],
		['phonenumbers', [['label' => 'Home', 'cc' => '30', 'phone1' => '', 'phone2' => ' ', 'phone3' => '-']], [['label' => '', 'cc' => '', 'phone1' => '', 'phone2' => '', 'phone3' => '7']]],
		['termlist', [['title' => '', 'text' => '']], [['title' => 'Term', 'text' => '']]],
		['color', [''], ['#ff0000']],
		['sharedmedia', [['url' => '', 'api_type' => '', 'media_id' => '', 'title' => '']], [['url' => 'https://youtu.be/abc', 'api_type' => 'youtube', 'media_id' => 'abc', 'embed_url' => '']]],
		['radio', [], ['pg']],
		['radio', [''], ['g']],
		['radio', ['not-an-option'], ['pg']],
		['select', [''], ['g']],
		['checkbox', [], ['g', 'pg']],
		['selectmultiple', [], ['pg']],
	];
	foreach ($cases as $i => [$type, $empty, $filled])
	{
		$check($m->isEmpty($saved($type, $empty)), 'Case ' . $i . ': an empty required ' . $type . ' field was accepted');
		$check(!$m->isEmpty($saved($type, $filled)), 'Case ' . $i . ': a filled required ' . $type . ' field was refused');
	}

	echo "PASS: an item form that leaves a required custom field empty is refused, other saves and fields that are not in the form are not\n";
}
