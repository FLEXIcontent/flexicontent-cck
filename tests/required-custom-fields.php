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
	 * 1b. Before any field handles its data: the required fields for which the form posted nothing. A field handler may
	 * do work that cannot be taken back (the "Account via submit" field creates the account and sends its mails), so a
	 * save that will be refused for a field left empty is refused before the handlers run
	 */

	$base = file_get_contents(__DIR__ . '/../admin/models/base/base.php');
	if (!preg_match('/\tprotected function getRequiredFieldsNotPosted\(.*?\R\t\}\R/s', $model, $notPosted)) throw new \RuntimeException('Missing getRequiredFieldsNotPosted()');
	if (!preg_match('/\tpublic function formatToArray\(\$value\)\R\t\{.*?\R\t\}\R/s', $base, $toArray)) throw new \RuntimeException('Missing formatToArray()');

	class RequiredUser { public $may = true; public function authorise($action, $asset) { return $this->may; } }
	eval('class NotPostedModel {
		' . $types[0] . $isEmpty[0] . $hasValue[0] . $toArray[0] . $notPosted[0] . '
		public function ask($fields, $data, $checkACL = true, $isSite = true, $user = null) { return $this->getRequiredFieldsNotPosted($fields, $data, $checkACL, $isSite, !$isSite, $user ?: new RequiredUser); }
	}');
	$f2 = static function ($type, array $params, $name, array $more = []) {
		return (object) array_merge(['name' => $name, 'id' => 5, 'label' => 'Label of ' . $name, 'field_type' => $type, 'iscore' => 0, 'valueseditable' => 0, 'formhidden' => 0, 'parameters' => new Params($params)], $more);
	};
	$n = new NotPostedModel();
	$form = [
		'a' => $f2('text', ['required' => '1'], 'a'), 'b' => $f2('radio', ['required' => '1'], 'b'), 'c' => $f2('email', ['required' => '1'], 'c'),
		'd' => $f2('text', [], 'd'), 'acc' => $f2('account_via_submit', ['required' => '1'], 'acc'), 'title' => $f2('title', ['required' => '1'], 'title', ['iscore' => 1]),
	];
	$check($n->ask($form, ['custom' => ['a' => ['x'], 'b' => ['1'], 'c' => ['a@b.c']]]) === [], 'A form with every required field posted was refused before the handlers');
	$check($n->ask($form, ['custom' => ['a' => 'x', 'b' => '0', 'c' => ['addr' => 'a@b.c']]]) === [], 'Posted values that are not lists (a text, 0, a list of properties) were seen as empty');
	$check($n->ask($form, ['custom' => ['b' => ['1'], 'c' => ['']]]) === ['Label of a', 'Label of c'], 'A field that was not posted, and a field posted empty, were not named');
	$check($n->ask($form, []) === ['Label of a', 'Label of b', 'Label of c'], 'A form without custom values: the three required fields of checked types');
	$check($n->ask($form, ['custom' => ['a' => '', 'b' => [], 'c' => [['addr' => '', 'text' => '']]]]) === ['Label of a', 'Label of b', 'Label of c'], 'Empty text, empty list and empty properties were seen as values');

	// A field that the form does not let the user fill keeps its stored value: it is never named here
	$hidden = static function (array $more, $isSite, $checkACL = true, $may = true) use ($n, $f2) {
		$user = new RequiredUser; $user->may = $may;
		return $n->ask(['a' => $f2('text', ['required' => '1'] + ($more['params'] ?? []), 'a', array_diff_key($more, ['params' => 1]))], [], $checkACL, $isSite, $user);
	};
	$check($hidden(['formhidden' => 1], true) === [] && $hidden(['formhidden' => 3], true) === [] && $hidden(['params' => ['frontend_hidden' => '1']], true) === [], 'A field hidden in the site form was required there');
	$check($hidden(['formhidden' => 1], false) === ['Label of a'] && $hidden(['params' => ['frontend_hidden' => '1']], false) === ['Label of a'], 'A field hidden in the site form only is required in the back-end form');
	$check($hidden(['formhidden' => 2], false) === [] && $hidden(['formhidden' => 3], false) === [] && $hidden(['params' => ['backend_hidden' => '1']], false) === [], 'A field hidden in the back-end form was required there');
	$check($hidden(['formhidden' => 2], true) === ['Label of a'], 'A field hidden in the back-end form only is required in the site form');
	$check($hidden(['valueseditable' => 1], true, true, false) === [] && $hidden(['valueseditable' => 1], true, true, true) === ['Label of a'], 'A field whose values the user may not edit was required, or one that the user may edit was skipped');
	$check($hidden(['formhidden' => 3, 'valueseditable' => 1], true, false, false) === ['Label of a'], 'A save that does not follow the form rules (no ACL check) looks at every field');

	// The question leaves the field objects as they were
	$probe = $f2('text', ['required' => '1'], 'a');
	$with  = $f2('text', ['required' => '1'], 'b', ['postdata' => ['kept']]);
	$n->ask(['a' => $probe, 'b' => $with], []);
	$check(!property_exists($probe, 'postdata') && $with->postdata === ['kept'], 'The early check changed the posted data of a field');

	// In saveFields(): before the first field handler, with the same condition as the check after the handlers
	$early = strpos($model, '$not_posted = $this->getRequiredFieldsNotPosted($fields, $data, $checkACL, $isSite, $isAdmin, $user);');
	$check($early !== false && $early < strpos($model, "call_FC_Field_Func(\$field_type, 'onBeforeSaveField'") && $early > strpos($model, 'function saveFields('), 'The early check does not run before the field handlers');
	$check(substr_count($model, 'if ($this->checkRequiredFields && ($isNew || (int) $old_item->type_id === (int) $item->type_id))') === 2, 'The early check and the check after the handlers do not have the same condition');
	$check(preg_match('/if \(\$not_posted\)\s*\{\s*\$this->missingRequiredFields = \$not_posted;\s*return \'abort\';/', $model) === 1, 'The early check does not refuse the save');

	// The account field is handled after all other fields: a field that refuses its value stops the save before it
	$check(preg_match('/protected static \$handledLastTypes = array\(([^)]*)\);/', $model, $last) === 1 && strpos($last[1], "'account_via_submit'") !== false, 'The account field is not in the list of fields that are handled last');
	$check(strpos($model, 'foreach(array_diff_key($fields, $handled_last) + $handled_last as $field)') < strpos($model, "call_FC_Field_Func(\$field_type, 'onBeforeSaveField'")
		&& strpos($model, 'foreach(array_diff_key($fields, $handled_last) + $handled_last as $field)') > $early, 'The field handlers do not run in the order that puts these fields last');
	$order = static function (array $fields, array $lastTypes) {
		$handled_last = array();
		foreach ($fields as $name => $f) if (in_array($f, $lastTypes, true)) $handled_last[$name] = $f;
		return array_keys(array_diff_key($fields, $handled_last) + $handled_last);
	};
	$check($order(['title' => 'title', 'acc' => 'account_via_submit', 'price' => 'text', '12' => 'select'], ['account_via_submit']) === ['title', 'price', 12, 'acc'], 'The order of the other fields changed, or the account field is not last');
	$check($order(['a' => 'text', 'b' => 'date'], ['account_via_submit']) === ['a', 'b'], 'A form without such a field changed its order');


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
