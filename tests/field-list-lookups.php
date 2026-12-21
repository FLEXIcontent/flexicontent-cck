<?php
namespace Joomla\CMS {
	class Factory {
		public static $app;
		public static function getApplication() { return self::$app; }
		public static function getContainer() { return self::$app; }
	}
}
namespace Joomla\CMS\User {
	class User {
		public $name, $profile;
		public function __construct(public $id) { $this->name = 'user' . $id; }
	}
	class UserHelper {
		public static $loads = 0;
		public static function getProfile($id) { self::$loads++; return (object) ['id' => $id]; }
	}
}
namespace Joomla\CMS\Helper {
	class ModuleHelper {
		public static $module;
		public static function getModuleById($id) { return $id === '1' ? self::$module : (object) ['id'=>0]; }
		public static function getModules($position) { return [self::$module]; }
	}
}
namespace Joomla\Registry {
	class Registry {
		public function __construct(public $values = []) { if (is_string($values)) $this->values = json_decode($values, true); }
		public function get($key, $default = null) { return $this->values[$key] ?? $default; }
		public function set($key, $value) { $this->values[$key] = $value; }
		public function toString() { return json_encode($this->values); }
	}
}
namespace Joomla\CMS\Router { class Route { public static function _($s) { return $s; } } }
namespace Joomla\CMS\Language { class Text { public static function _($s) { return $s; } } }
namespace Joomla\CMS\Filter { class OutputFilter { public static function stringURLUnicodeSlug($s) { return $s; } } }
namespace Joomla\String { class StringHelper { public static function strtolower($s) { return strtolower($s); } } }
namespace {
	use Joomla\CMS\Factory;
	use Joomla\CMS\User\UserHelper;
	use Joomla\CMS\Helper\ModuleHelper;
	use Joomla\Registry\Registry;
	define('_JEXEC', 1);
	define('JPATH_SITE', __DIR__);
	define('JPATH_ADMINISTRATOR', __DIR__);
	define('DS', DIRECTORY_SEPARATOR);

	class FCField {
		public function setField($field) {}
		public function setItem($item) {}
		public function checkRenderConds($prop, $view) { return true; }
		public static $shown = true;
		public function rendersInCurrentView($field) { return self::$shown; }
		public static function getViewPath($type, $layout) { return __DIR__ . '/../plugins/flexicontent_fields/authoritems/tmpl/value_default.php'; }
	}
	class FlexicontentHelperRoute {
		public static $slugs = [];
		public static function getCategoryRoute($a, $b, $params) { return self::$slugs[] = $params['authorid']; }
	}
	class Services {
		public $input, $renderedParams, $contacts = 0, $renders = 0, $lookups = 0, $modules = 0, $query;
		public function __construct() { $this->input = $this; }
		public function getCmd($key, $default) { return $default; }
		public function getDocument() { return $this; }
		public function loadRenderer($type) { return $this; }
		public function get($service) { return $this; }
		public function setQuery($s) { $this->query = $s; return $this; }
		public function loadUserById($id) { $this->lookups++; return (object) ['username'=>'fallback']; }
		public function loadObjectList($key) { $this->contacts++; return [1=>(object)['id'=>123]]; }
		public function loadObject() { $this->modules++; return str_ends_with($this->query, '2') ? (object)['id'=>2] : null; }
		public function render($module, $params) { $this->renders++; $this->renderedParams = json_decode($module->params, true); return 'module'; }
	}
	function checkList($test, $label) { if (!$test) throw new RuntimeException($label); }
	$app = Factory::$app = new Services();
	ModuleHelper::$module = (object) ['id'=>1, 'params'=>'{}'];
	foreach (['authoritems','fcloadmodule','jprofile'] as $type) {
		require __DIR__ . '/../plugins/flexicontent_fields/' . $type . '/' . $type . '.php';
		$class = 'plgFlexicontent_fields' . $type;
		$class::$field_types = [$type];
	}
	$author = (new ReflectionClass(plgFlexicontent_fieldsAuthoritems::class))->newInstanceWithoutConstructor();
	$module = (new ReflectionClass(plgFlexicontent_fieldsFcloadmodule::class))->newInstanceWithoutConstructor();
	$profile = new class extends plgFlexicontent_fieldsJProfile {
		public function __construct() {}
		public function listing($field, $values) {
			$prop = 'display';
			$pretext = $posttext = '';
			$multiple = true;
			$is_ingroup = $itemprop = false;
			$field->display = [];
			include __DIR__ . '/../plugins/flexicontent_fields/jprofile/tmpl/value_default.php';
			return $field->display;
		}
	};
	// File and media file: one statement for the files of a list, none for a hidden field, and ids that are not found are asked once
	foreach (['file', 'mediafile'] as $type) {
		// The two methods of the plugin, in a class of their own: the plugin file needs the installed site
		$source = file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/' . $type . '/' . $type . '.php');
		checkList(preg_match('/\n\tpublic function onPrepareItemsDisplay\(.*?\n\t}\n/s', $source, $prepare)
			&& preg_match('/\n\tfunction getFileData\(.*?\n\t}\n/s', $source, $lookup), $type . ': methods found');
		eval('use Joomla\CMS\Factory; class FileLookups' . $type . ' extends FCField {' . $prepare[0] . $lookup[0] . '}');
		$files = new ('FileLookups' . $type)();
		$f = (object) ['id' => 7, 'parameters' => new Registry()];
		$list = array_map(static function ($id) { return (object) ['fieldvalues' => [7 => [$id]]]; }, range(1, 20));
		$before = $app->contacts;
		FCField::$shown = false;
		$files->onPrepareItemsDisplay($f, $list, 'category');
		checkList($app->contacts === $before, $type . ': no file query for a field that the view does not show');
		FCField::$shown = true;
		$files->onPrepareItemsDisplay($f, $list, 'category');
		foreach (range(1, 20) as $id) $found = $files->getFileData($id, true);
		checkList($app->contacts === $before + 1, $type . ': one file query for the list, files that are missing included');
		checkList(is_object($files->getFileData(1, true)) && $files->getFileData(2, true) === null && $files->getFileData([1, 2], true) === [1 => $files->getFileData(1, true)], $type . ': only found files are returned');
		$files->getFileData(2, false);
		checkList($app->contacts === $before + 2, $type . ': the lookup that includes unpublished files asks on its own');
	}
	$a = (object) ['field_type'=>'authoritems', 'label'=>'Author', 'parameters'=>new Registry()];
	$m = (object) ['field_type'=>'fcloadmodule', 'label'=>'Module', 'parameters'=>new Registry(['modules'=>1]), 'id'=>4, 'value'=>[]];
	$j = (object) ['parameters'=>new Registry(['display_text'=>'{{user->name}} __profile_url__'])];
	$authors = array_map(static function ($id) { return (object) ['created_by' => $id]; }, range(1,20));
	$app->contacts = 0;
	FCField::$shown = false;
	$profile->onPrepareItemsDisplay($j, $authors, 'category');
	checkList($app->contacts === 0, 'No contact query for a field that the view does not show');
	FCField::$shown = true;
	$profile->onPrepareItemsDisplay($j, array_map(static function ($id) { return (object) ['created_by' => $id]; }, range(1,20)), 'category');
	checkList($app->contacts === 1 && str_contains($app->query, '19,20)'), 'One contact query for the entire list');
	foreach (range(1,20) as $id) {
		$item = (object) ['created_by'=>$id, 'cuname'=>'user'.$id];
		$author->onDisplayFieldValue($a, $item);
		$module->onDisplayFieldValue($m, $item);
		$profile->listing($j, [$id]);
	}
	checkList(count(FlexicontentHelperRoute::$slugs)===20 && FlexicontentHelperRoute::$slugs[19]==='20:user20' && !$app->lookups, 'Author usernames');
	checkList(!$app->modules && $app->renders===20, 'Assigned module');
	$author->onDisplayFieldValue($a, (object)['created_by'=>99]);
	checkList($app->lookups===1 && end(FlexicontentHelperRoute::$slugs)==='99:fallback', 'Fallback author');
	$html = $profile->listing($j, range(1,20));
	checkList(str_contains($html[0], 'id=123') && str_contains($html[19], 'user20') && $app->contacts===1 && UserHelper::$loads===0, 'Cache contact hits and misses');
	$j->parameters->set('load_user_profile', 1);
	$profile->listing($j, range(1,20));
	$profile->listing($j, range(1,20));
	checkList(UserHelper::$loads===20 && $app->contacts===1, 'Opt-in profile loads once per user');
	foreach ([2,3] as $id) {
		$m->parameters->set('modules',$id);
		$m->display = null;
		foreach (range(1,20) as $n) $module->onDisplayFieldValue($m,$item);
		checkList(($id===2) === ($m->display===null), 'Missing versus unassigned module');
	}
	checkList($app->modules===2 && $app->renders===20, 'Unassigned module');

	// A second field can use the same module without an item-specific override.
	ModuleHelper::$module->params = '{"count":"5"}';
	$m->parameters = new Registry(['modules'=>1, 'mod_params'=>'Number!!count']);
	$m->value = [['count'=>'2']];
	$module->onDisplayFieldValue($m, $item);
	checkList($app->renderedParams['count'] === '2', 'Apply the item override');
	$other = (object) ['field_type'=>'fcloadmodule', 'label'=>'Other', 'parameters'=>new Registry(['modules'=>1]), 'id'=>5, 'value'=>[]];
	$module->onDisplayFieldValue($other, (object) ['id'=>101]);
	checkList($app->renderedParams['count'] === '5', 'Keep the shared module defaults for the next field');

	echo "20 authors, contact hits and misses, opt-in profile and module lookups passed\n";
}
