<?php
/**
 * Run the real option-building code of the item layout and category layout selects:
 * a stored layout that the list cannot show must stay selectable, so that saving the unchanged form posts it back.
 */
namespace Joomla\CMS\HTML {
	class HTMLHelper { public static function _($key, $value = null, $text = null) { if ($key !== 'select.option') throw new \RuntimeException('Unexpected helper ' . $key); return (object) ['value' => $value, 'text' => $text]; } }
}
namespace Joomla\CMS\Language {
	class Text {
		public static $strings = [];
		public static function _($key) { return self::$strings[$key] ?? $key; }
		public static function sprintf($key, ...$args) { return vsprintf(self::$strings[$key] ?? $key, $args); }
	}
}
namespace Joomla\CMS {
	class Factory { public static $messages = []; public static function getApplication() { return new class { public function enqueueMessage($text, $type = '') { Factory::$messages[] = $text; } }; } }
}
namespace Joomla\Filesystem {
	class Path { public static function clean($path) { return $path; } }
}
namespace {
	use Joomla\CMS\Language\Text;

	// The texts of the extra option come from the admin language file
	$ini = file_get_contents(__DIR__ . '/../admin/language/en-GB/en-GB.com_flexicontent.ini');
	foreach (['FLEXI_LAYOUT_NOT_INSTALLED', 'FLEXI_LAYOUT_NOT_ALLOWED_FOR_TYPE', 'FLEXI_TYPE_DEFAULT', 'FLEXI_USE_GLOBAL'] as $key)
	{
		if (preg_match('/^' . $key . '="([^"]*)"\s*$/m', $ini, $m)) Text::$strings[$key] = $m[1];
	}

	/**
	 * Build the options with the element's own code, then do what a browser does with an untouched single select:
	 * post the selected option, which is the option of the current value, else the first option.
	 */
	$render = static function ($file, array $case) {
		$source = file_get_contents(__DIR__ . '/../admin/elements/' . $file);
		if (!preg_match('/\t\t\$layouts = array\(\);\R.*?(?=\t\t\$fieldname\t= \$this->name;)/s', $source, $match)) throw new RuntimeException($file . ': option-building code not found');

		$field = new class {
			public $form, $fieldname, $group, $element;
			public function build($__code, $attributes, $view, $tmpls, $tmpls_all, $value, $type_default_layout, $type_default_layout_mobile)
			{
				eval($__code);
				return $layouts;
			}
		};
		$field->fieldname = $case['name'] ?? 'ilayout';
		$field->group     = $case['group'] ?? 'attribs';
		$field->element   = ['default' => $case['default'] ?? null];
		$field->form      = array_key_exists('formdata', $case)
			? new class($case['formdata']) { private $v; public function __construct($v) { $this->v = $v; } public function getValue($name, $group = null, $default = null) { return $this->v ?? $default; } }
			: null;

		$all   = array_map(static function ($name) { return (object) ['name' => $name]; }, $case['installed']);
		$shown = array_values(array_filter($all, static function ($tmpl) use ($case) { return empty($case['allowed']) || in_array($tmpl->name, $case['allowed'], true); }));

		$options = $field->build($match[0], ['name' => $field->fieldname] + ($case['attributes'] ?? []), $case['view'] ?? 'item', $shown, (object) $all, $case['value'], 'items-tabbed', '');
		$values  = array_map(static function ($option) { return (string) $option->value; }, $options);
		$texts   = array_combine($values, array_map(static function ($option) { return (string) $option->text; }, $options));
		$posted  = in_array((string) $case['value'], $values, true) ? (string) $case['value'] : ($values[0] ?? null);

		return ['values' => $values, 'texts' => $texts, 'posted' => $posted];
	};

	$installed = ['faq', 'grid', 'items-tabbed', 'table', 'table-rh'];

	foreach (['itemlayout.php' => 'ilayout', 'categorylayout.php' => 'clayout'] as $file => $name)
	{
		$base = ['name' => $name, 'installed' => $installed];

		// The reported case: the stored layout has no template folder (demo item: "default")
		$r = $render($file, $base + ['value' => 'default', 'formdata' => 'default']);
		if ($r['posted'] !== 'default') throw new RuntimeException($file . ': an unchanged save posts ' . var_export($r['posted'], true) . ' instead of the stored layout "default"');
		if (!isset(Text::$strings['FLEXI_LAYOUT_NOT_INSTALLED']) || $r['texts']['default'] !== 'default (not installed)') throw new RuntimeException($file . ': the missing layout is not marked as not installed: ' . var_export($r['texts']['default'] ?? null, true));
		if (array_slice($r['values'], 0, 6) !== array_merge([''], $installed) || count($r['values']) !== 7) throw new RuntimeException($file . ': the installed layouts are no longer offered as before');

		// The value is set on the field while the form holds no data for it (category and author forms do this)
		$r = $render($file, $base + ['value' => 'default', 'formdata' => null, 'default' => '']);
		if ($r['posted'] !== 'default') throw new RuntimeException($file . ': a value set on the field is not kept');

		// The field was created without a form
		$r = $render($file, $base + ['value' => 'default']);
		if ($r['posted'] !== 'default') throw new RuntimeException($file . ': a value of a field without form is not kept');

		// A stored layout that equals the XML default is still a stored layout
		$r = $render($file, $base + ['value' => 'gone', 'formdata' => 'gone', 'default' => 'gone']);
		if ($r['posted'] !== 'gone') throw new RuntimeException($file . ': a stored layout that equals the XML default is not kept');

		// Nothing stored: a new record keeps the list as it was, also when the XML default is not installed
		foreach ([['value' => '', 'formdata' => ''], ['value' => null, 'formdata' => null], ['value' => 'gone', 'formdata' => null, 'default' => 'gone']] as $empty)
		{
			$r = $render($file, $base + $empty);
			if ($r['values'] !== array_merge([''], $installed)) throw new RuntimeException($file . ': an extra option was added although nothing is stored: ' . json_encode($r['values']));
		}

		// A listed layout gets no second option
		$r = $render($file, $base + ['value' => 'grid', 'formdata' => 'grid']);
		if ($r['values'] !== array_merge([''], $installed) || $r['posted'] !== 'grid') throw new RuntimeException($file . ': a listed layout changed the list');
	}

	// Type form: the list has no empty first option, so the browser used to post the first installed layout
	$r = $render('itemlayout.php', ['installed' => $installed, 'view' => 'type', 'value' => 'default', 'formdata' => 'default', 'default' => 'grid']);
	if ($r['values'][0] !== 'faq' || $r['posted'] !== 'default') throw new RuntimeException('Type form: an unchanged save replaces the stored default layout by ' . var_export($r['posted'], true));

	// Item form: the layout exists but the item type no longer allows it
	$r = $render('itemlayout.php', ['installed' => $installed, 'allowed' => ['grid', 'table', 'items-tabbed'], 'value' => 'faq', 'formdata' => 'faq']);
	if ($r['posted'] !== 'faq' || $r['texts']['faq'] !== 'faq (not allowed for this type)') throw new RuntimeException('Item form: a stored layout that the type does not allow is not kept or not marked: ' . json_encode($r));
	if ($r['values'] !== ['', 'grid', 'items-tabbed', 'table', 'faq']) throw new RuntimeException('Item form: the allowed layouts are no longer offered as before');

	/**
	 * Saving a layout name without template folder must add nothing to the record's parameters:
	 * run the real flexicontent_tmpl::validateLayoutData(), whose result the model merges into them
	 */
	define('DS', DIRECTORY_SEPARATOR);
	define('JPATH_SITE', __DIR__ . DS . 'fixtures' . DS . 'no-such-site');
	$source = file_get_contents(__DIR__ . '/../site/classes/helpers/tmpl.php');
	if (!preg_match('/\tstatic function validateLayoutData\(.*?\R\t\}\R/s', $source, $match)) throw new RuntimeException('validateLayoutData() not found');
	if (!preg_match('/\tstatic function isLayoutName\(.*?\R\t\}\R/s', $source, $is_name)) throw new RuntimeException('isLayoutName() not found');
	eval('use Joomla\CMS\Factory; use Joomla\Filesystem\Path; class flexicontent_tmpl_under_test {' . $match[0] . $is_name[0] . '}');

	$layout = (object) ['type' => 'item', 'name' => 'default', 'fset' => 'attribs', 'cssprep_save' => true];
	$result = flexicontent_tmpl_under_test::validateLayoutData(['some_param' => '1'], new stdClass, $layout);
	if ($result !== []) throw new RuntimeException('A layout without template folder adds to the saved parameters: ' . json_encode($result));

	// A layout name is the name of one folder: a name that leads to another folder is not a layout name
	foreach (['default', 'items-tabbed', 'my_layout', 'grid 2', 'blog.v2'] as $name)
	{
		if (!flexicontent_tmpl_under_test::isLayoutName($name)) throw new RuntimeException('A folder name is refused as layout name: ' . $name);
	}
	foreach (['', '.', '..', '../default', 'default/..', 'a/b', 'a\\b', '..\\x', 'c:x', "a\0b", "a\nb", null, 12, ['default']] as $name)
	{
		if (flexicontent_tmpl_under_test::isLayoutName($name)) throw new RuntimeException('Accepted as layout name: ' . json_encode($name));
	}

	echo "PASS: the layout selects keep a stored layout that is not installed or not allowed, and saving it adds no stray parameter\n";
}
