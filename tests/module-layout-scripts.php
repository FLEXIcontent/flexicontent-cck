<?php
/**
 * Exercise the module and FLEXIcontent framework loader with a recording Joomla document.
 * Run each mode in a fresh PHP process because the loader remembers requests for the page.
 * php tests/module-layout-scripts.php [yes|manual|admin]
 */
namespace Joomla\CMS {
	class Factory {
		public static $app;
		public static function getApplication() { return self::$app; }
	}
}
namespace Joomla\CMS\Component {
	class ComponentHelper {
		public static $params;
		public static function getParams($name) { return self::$params; }
	}
}
namespace Joomla\CMS\Language {
	class Text { public static function script(...$args) {} }
}
namespace Joomla\CMS\HTML {
	class HTMLHelper { public static function _(...$args) {} }
}
namespace Joomla\CMS\Uri {
	class Uri {
		public static function root($path = false) { return '/site'; }
		public static function base($path = false) { return '/site'; }
	}
}
namespace Joomla\Filesystem {
	class Path { public static function clean($path) { return str_replace('\\', '/', $path); } }
}
namespace {
	define('_JEXEC', 1);
	define('JVERSION', '5.4.0');
	define('FLEXI_J40GE', true);
	define('FLEXI_J37GE', true);
	define('FLEXI_VHASH', 'test');
	define('JPATH_THEMES', '/site/templates');
	require __DIR__ . '/../site/classes/helpers/html.php';
	require __DIR__ . '/../modules/mod_flexicontent/helper.php';

	class Settings {
		public function __construct(private array $values) {}
		public function get($key, $fallback = null) { return $this->values[$key] ?? $fallback; }
	}

	$mode = $argv[1] ?? 'default';
	$config = simplexml_load_file(__DIR__ . '/../admin/config.xml');
	$manifest = simplexml_load_file(__DIR__ . '/../modules/mod_flexicontent/mod_flexicontent.xml');
	$globalField = $config->xpath("//field[@name='loadfw_flexi_lib']")[0];
	$moduleField = $manifest->xpath("//fieldset[@name='advanced']/field[@name='add_flexi_js']")[0];
	if ((string) $globalField['default'] !== '1' || (string) $moduleField['default'] !== ''
		|| array_map('strval', $globalField->xpath('option/@value')) !== ['1', '2']
		|| array_map('strval', $moduleField->xpath('option/@value')) !== ['', '1', '0']) {
		throw new RuntimeException('Unexpected library settings or defaults');
	}

	$app = new class {
		public $input, $client;
		public $scripts = [];
		public function isClient($name) { return $name === $this->client; }
		public function getIdentity() { return (object) ['id' => 0]; }
		public function getDocument() { return $this; }
		public function getWebAssetManager() { return $this; }
		public function useScript($name) { $this->scripts[] = $name; return $this; }
		public function addScript($url, ...$args) { $this->scripts[] = basename($url); }
		public function addScriptDeclaration($js) {}
	};
	$app->client = $mode === 'admin' ? 'administrator' : 'site';
	$app->input = (object) ['cookie' => new Settings(['fc_uid' => 'p'])];
	\Joomla\CMS\Factory::$app = $app;

	// Isolate shared layout scripts from language routing and the dropdown widget.
	$values = ['loadfw_flexi_js_common' => 0, 'loadfw_select2' => 0, 'page_reloading_enable' => 0];
	if ($mode === 'manual' || $mode === 'admin') $values['loadfw_flexi_lib'] = '2';
	$global = \Joomla\CMS\Component\ComponentHelper::$params = new Settings($values);
	$module = static function ($override, $setting = null) use ($global) {
		$file = $override ? '/site/templates/custom/html/mod_flexicontent/list.php' : '/site/modules/mod_flexicontent/tmpl/list.php';
		$params = new Settings($setting === null ? [] : ['add_flexi_js' => $setting]);
		modFlexicontentHelper::loadLayoutScripts($file, $params, $global);
	};
	$check = static function ($expected, $message) use ($app) {
		if ($app->scripts !== $expected) throw new RuntimeException($message . ' ' . json_encode($app->scripts));
	};
	$library = ['form-utils.js', 'joomla.dialog-autocreate', 'messages', 'flexi-lib.js'];
	$layout = array_merge(['tmpl-common.js'], $library);

	if ($mode === 'admin') {
		flexicontent_html::loadFramework('flexi-lib');
		$check($library, 'Manual frontend loading affected the administrator');
	} elseif ($mode === 'yes') {
		$module(false, '1');
		$check($layout, 'Yes did not request shared scripts for a built-in layout');
	} elseif ($mode === 'manual') {
		$module(true);
		$module(true, '1');
		flexicontent_html::loadFramework('flexi-lib');
		$check([], 'Manual frontend loading was ignored');
		flexicontent_html::loadFramework('form-utils');
		$check(['form-utils.js'], 'An independent dependency was blocked');
	} else {
		$module(false);
		$module(false, '');
		$module(true, '0');
		$module(true, 0);
		$check([], 'Plain lists and opted-out overrides must not request shared scripts');
		$module(true);
		$check($layout, 'An existing override lost its shared scripts');
		$module(true, '0');
		$module(false, '1');
		$check($layout, 'A second module removed or duplicated shared scripts');
	}
	echo "Module layout scripts ($mode) passed\n";
}
