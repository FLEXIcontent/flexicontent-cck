<?php
/**
 * Joomla keeps one copy of a cached module for all pages and guests. The system plugin switches this off for the modules
 * whose settings give another result per page or per guest. Runs the real listener and the real check, no Joomla needed.
 *
 *   php tests/module-cache-by-page.php
 */
namespace Joomla\CMS {
	final class Factory
	{
		public static $caching = 1;
		public static $request = array();
		public static function getApplication() { return new class { public function get($name) { return Factory::$caching; }
			public function getInput() { return $this; }
			public function getCmd($name) { return Factory::$request[$name] ?? ''; } }; }
	}
}
namespace Joomla\Registry {
	final class Registry
	{
		private $data;
		public function __construct($json) { $this->data = json_decode((string) $json, true) ?: array(); }
		public function get($name, $default = null) { return isset($this->data[$name]) && $this->data[$name] !== '' ? $this->data[$name] : $default; }
		public function set($name, $value) { $this->data[$name] = $value; }
		public function __toString() { return json_encode($this->data); }
	}
}
namespace {
	use Joomla\CMS\Factory;

	$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php'));

	if (!preg_match('~\n\tpublic static function moduleDiffersPerPage\(.*?\n\t\}\n~s', $source, $check)
		|| !preg_match("~addListener\('onAfterCleanModuleList', (static function \(\\\$event\) \{\n[^\n]*get\('caching'\).*?\n\t\t\t\})\);~s", $source, $listener))
	{
		fwrite(STDERR, "FAILED: the cache of modules that differ per page is not switched off\n");
		exit(1);
	}

	eval('namespace Checked; use Joomla\CMS\Factory; use Joomla\Registry\Registry; final class Plugin {' . $check[0] . ' public static function listener() { return ' . $listener[1] . '; } }');

	$cached = function ($name, array $params) {
		$module = (object) array('module' => $name, 'params' => json_encode($params + array('cache' => '1')));
		$event  = new class(array($module)) { public function __construct(private $modules) {} public function getModules() { return $this->modules; } };
		(Checked\Plugin::listener())($event);
		return !empty(json_decode($module->params, true)['cache']);
	};

	$all   = array('category', 'item', 'favourites', 'tags', 'flexicontent', 'search', 'others');
	$list  = 'mod_flexicontent';
	$cloud = 'mod_flexitagcloud';
	$cases = array(
		// module, settings, still cached
		array('mod_custom', array('show_in_views' => array('item')), true),
		array($list, array(), true),
		array($list, array('show_in_views' => $all, 'enable_php_rule' => '0', 'php_rule' => 'return true;', 'method_curitem' => '0', 'behaviour_cat' => '0', 'fields' => 'text1,voting'), true),
		array($list, array('show_in_views' => array('__SAVED__')), true),
		array($list, array('show_in_views' => array('__SAVED__', 'item')), false),
		array($list, array('enable_php_rule' => '1', 'php_rule' => 'return true;'), false),
		array($list, array('behaviour_dates' => '1', 'date_compare' => '0'), true),
		array($list, array('behaviour_dates' => '1', 'date_compare' => '1'), false),
		array($list, array('itemid_force' => '1'), false),
		array($list, array('itemid_force' => '2'), true),
		array($list, array('fields' => 'text1, favourites'), false),
		array($list, array('fields_feat' => array('text1', 'favourites')), false),
		array($list, array('use_fields' => '0', 'fields' => 'favourites'), true),
		array($list, array('fields' => 'my_favourites_text'), true),
		array($cloud, array(), false),
		array($cloud, array('method' => '3', 'method_types' => '1'), false),
		array($cloud, array('method' => '3', 'method_types' => '2'), true),
		array('mod_flexiadvsearch', array(), false),
		array('mod_flexigooglemap', array(), false),
	);

	foreach (array('method_curitem', 'method_curuserfavs', 'behaviour_cat', 'behaviour_types', 'behaviour_auth', 'behaviour_items', 'behaviour_filt', 'currcat_custom_display') as $option)
	{
		$cases[] = array($list, array($option => '1'), false);
	}

	$failures = array();

	foreach ($cases as list($name, $params, $expected))
	{
		if ($cached($name, $params) !== $expected) $failures[] = $name . ' ' . json_encode($params) . ($expected ? ' should stay cached' : ' must not be cached');
	}

	if ($cached('mod_flexiadvsearch', array('cache' => '0'))) $failures[] = 'a module without cache stays without cache';

	// Fixed selections still render active item and category classes on these requests.
	$requests = array(
		array('com_flexicontent', 'item', false),
		array('com_content', 'article', false),
		array('com_flexicontent', 'category', false),
		array('com_flexicontent', 'tags', true),
		array('com_contact', 'category', true),
	);
	foreach ($requests as list($option, $view, $expected))
	{
		Factory::$request = compact('option', 'view');
		if ($cached($list, array()) !== $expected) $failures[] = "Unexpected cache setting for $option $view";
	}
	Factory::$request = array();

	// Without Joomla's cache nothing is changed
	Factory::$caching = 0;
	if (!$cached('mod_flexiadvsearch', array())) $failures[] = 'the settings change while the cache is off';

	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo 'module-cache-by-page: ' . (count($cases) + count($requests) + 2) . " checks passed\n";
}
