<?php
/**
 * Run the real getInput() of the "allowed item layouts" and "allowed / displayed category layouts" multi-selects:
 * a stored name whose template folder is missing must stay a selected option, so that saving the unchanged form posts it back.
 */
namespace Joomla\CMS\HTML {
	class HTMLHelper
	{
		public static function _($key, ...$args)
		{
			if ($key === 'select.option') return (object) ['value' => $args[0], 'text' => $args[1]];
			if ($key === 'select.genericlist') return ['options' => $args[0], 'name' => $args[1], 'attribs' => $args[2], 'selected' => $args[5]];
			throw new \RuntimeException('Unexpected helper ' . $key);
		}
	}
}
namespace Joomla\CMS\Language {
	class Text {
		public static $strings = [];
		public static function _($key) { return self::$strings[$key] ?? $key; }
		public static function sprintf($key, ...$args) { return vsprintf(self::$strings[$key] ?? $key, $args); }
	}
}
namespace {
	use Joomla\CMS\Language\Text;

	// The installed templates, in the shape that flexicontent_tmpl::getTemplates() returns them
	class flexicontent_tmpl
	{
		public static $installed = [];

		public static function getTemplates()
		{
			$list = new stdClass;
			foreach (self::$installed as $name) $list->$name = (object) ['name' => $name];

			return (object) ['items' => self::$installed ? $list : false, 'category' => self::$installed ? $list : false];
		}
	}

	// The text of the extra option comes from the admin language file
	$ini = file_get_contents(__DIR__ . '/../admin/language/en-GB/en-GB.com_flexicontent.ini');
	if (!preg_match('/^FLEXI_LAYOUT_NOT_INSTALLED="([^"]*)"\s*$/m', $ini, $m)) throw new RuntimeException('Language string FLEXI_LAYOUT_NOT_INSTALLED not found');
	Text::$strings['FLEXI_LAYOUT_NOT_INSTALLED'] = $m[1];

	/**
	 * Render the list with the element's own getInput(), then do what a browser does with an untouched multi-select:
	 * post the options that are selected, which are the options whose value is in the selected values
	 */
	$render = static function ($file, array $case) {
		$class = 'layout_list_under_test_' . preg_replace('/\W/', '_', $file);

		if (!class_exists($class, false))
		{
			$source = file_get_contents(__DIR__ . '/../admin/elements/' . $file);
			if (!preg_match('/\tprotected function getInput\(\)\R\t\{\R.*?\R\t\}\R/s', $source, $match)) throw new RuntimeException($file . ': getInput() not found');
			eval('class ' . $class . ' { public $element, $value, $name, $id, $form, $fieldname, $group; ' . str_replace('protected function getInput', 'public function getInput', $match[0]) . '}');
		}

		$field = new $class;
		$field->fieldname = $case['name'];
		$field->group     = $case['group'] ?? 'attribs';
		$field->name      = 'jform[' . $field->group . '][' . $field->fieldname . '][]';
		$field->id        = 'jform_' . $field->group . '_' . $field->fieldname;
		$field->value     = $case['value'];
		$field->element   = new SimpleXMLElement('<field name="' . $field->fieldname . '" type="' . basename($file, '.php') . '" default="' . ($case['default'] ?? '') . '" multiple="true" size="12" />');
		$field->form      = array_key_exists('formdata', $case)
			? new class($case['formdata']) { private $v; public function __construct($v) { $this->v = $v; } public function getValue($name, $group = null, $default = null) { return $this->v ?? $default; } }
			: null;

		flexicontent_tmpl::$installed = $case['installed'];
		$list = $field->getInput();

		if (strpos($list['attribs'], 'multiple="multiple"') === false) throw new RuntimeException($file . ': the list is no longer a multi-select');

		$values   = array_map(static function ($option) { return (string) $option->value; }, (array) $list['options']);
		$texts    = array_combine($values, array_map(static function ($option) { return (string) $option->text; }, (array) $list['options']));
		$selected = array_map('strval', (array) $list['selected']);
		$posted   = array_values(array_filter($values, static function ($value) use ($selected) { return in_array($value, $selected, true); }));

		return ['values' => $values, 'texts' => $texts, 'posted' => $posted];
	};

	$installed = ['faq', 'grid', 'items-tabbed', 'table', 'table-rh'];
	$fields    = ['ilayoutlist.php' => ['allowed_ilayouts'], 'clayoutlist.php' => ['displayed_clayouts', 'allowed_clayouts']];

	foreach ($fields as $file => $names) foreach ($names as $name)
	{
		$base = ['name' => $name, 'installed' => $installed];
		$who  = $file . ' (' . $name . ')';

		// One installed and one missing template: the missing name is posted back and is marked
		$r = $render($file, $base + ['value' => ['grid', 'gone'], 'formdata' => ['grid', 'gone']]);
		if ($r['posted'] !== ['grid', 'gone']) throw new RuntimeException($who . ': an unchanged save posts ' . json_encode($r['posted']) . ' instead of the stored list ["grid","gone"]');
		if (($r['texts']['gone'] ?? null) !== 'gone (not installed)') throw new RuntimeException($who . ': the missing template is not marked as not installed: ' . var_export($r['texts']['gone'] ?? null, true));
		if ($r['values'] !== array_merge($installed, ['gone'])) throw new RuntimeException($who . ': the installed templates are no longer offered as before: ' . json_encode($r['values']));
		if ($r['texts']['grid'] !== 'grid') throw new RuntimeException($who . ': an installed template got another text');

		// Only missing templates: the list must not be posted empty, because an empty list means "no restriction"
		$r = $render($file, $base + ['value' => ['gone', 'gone-two'], 'formdata' => ['gone', 'gone-two']]);
		if ($r['posted'] !== ['gone', 'gone-two']) throw new RuntimeException($who . ': a list that names only missing templates is posted as ' . json_encode($r['posted']));

		// Stored as a string with a separator (older records), also when there are no installed templates at all
		foreach (['grid|gone', 'grid,gone'] as $string)
		{
			$r = $render($file, $base + ['value' => $string, 'formdata' => $string]);
			if ($r['posted'] !== ['grid', 'gone']) throw new RuntimeException($who . ': the stored string ' . $string . ' is posted as ' . json_encode($r['posted']));
		}
		$r = $render($file, ['name' => $name, 'installed' => [], 'value' => ['gone'], 'formdata' => ['gone']]);
		if ($r['posted'] !== ['gone']) throw new RuntimeException($who . ': a stored name is lost when no template is installed');

		// The value is set on the field while the form holds no data for it (the category form does this), or the field has no form
		$r = $render($file, $base + ['value' => ['grid', 'gone'], 'formdata' => null]);
		if ($r['posted'] !== ['grid', 'gone']) throw new RuntimeException($who . ': a value set on the field is not kept');
		$r = $render($file, $base + ['value' => ['grid', 'gone']]);
		if ($r['posted'] !== ['grid', 'gone']) throw new RuntimeException($who . ': a value of a field without form is not kept');

		// A stored list that equals the XML default is still a stored list
		$r = $render($file, $base + ['value' => ['grid', 'gone'], 'formdata' => ['grid', 'gone'], 'default' => 'grid|gone']);
		if ($r['posted'] !== ['grid', 'gone']) throw new RuntimeException($who . ': a stored list that equals the XML default is not kept');

		// Nothing stored: a new record keeps the list as it was, also when the XML default names a template that is not installed
		foreach ([['value' => '', 'formdata' => ''], ['value' => null, 'formdata' => null], ['value' => [], 'formdata' => []], ['value' => 'grid|gone', 'formdata' => null, 'default' => 'grid|gone']] as $empty)
		{
			$r = $render($file, $base + $empty);
			if ($r['values'] !== $installed) throw new RuntimeException($who . ': an extra option was added although nothing is stored: ' . json_encode($r['values']));
		}

		// Installed templates only: no second option, and a name stored twice gets one option
		$r = $render($file, $base + ['value' => ['grid', 'table'], 'formdata' => ['grid', 'table']]);
		if ($r['values'] !== $installed || $r['posted'] !== ['grid', 'table']) throw new RuntimeException($who . ': a list of installed templates changed the options');
		$r = $render($file, $base + ['value' => ['gone', 'grid', 'gone', ''], 'formdata' => ['gone', 'grid', 'gone', '']]);
		if ($r['values'] !== array_merge($installed, ['gone'])) throw new RuntimeException($who . ': a name stored twice, or an empty name, got its own option: ' . json_encode($r['values']));
	}

	echo "PASS: the layout multi-selects keep stored names of templates that are not installed\n";
}
