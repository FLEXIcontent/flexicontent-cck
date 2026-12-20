<?php
namespace Joomla\CMS {
	class Factory {
		public static $app;
		public static function getApplication() { return self::$app; }
	}
}
namespace Joomla\CMS\Plugin { class CMSPlugin { public $params; } }
namespace Joomla\CMS\Uri { class Uri { public static function getInstance() { return 'index.php'; } } }
namespace {
	use Joomla\CMS\Factory;
	define('JVERSION', '6.2.2');
	define('_JEXEC', 1);
	define('JPATH_ADMINISTRATOR', sys_get_temp_dir() . '/fc-featured-' . bin2hex(random_bytes(6)));
	$folder = JPATH_ADMINISTRATOR . '/components/com_flexicontent';
	mkdir($folder, 0700, true);
	touch($folder . '/defineconstants.php');
	try {
		require dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php';
	} finally {
		unlink($folder . '/defineconstants.php');
		rmdir($folder);
		rmdir(dirname($folder));
		rmdir(JPATH_ADMINISTRATOR);
	}

	$app = Factory::$app = new class {
		public $input, $values, $target;
		public function getIdentity() { return $this; }
		public function getAuthorisedGroups() { return [8]; }
		public function get($key, $default) { return $this->values[$key] ?? $default; }
		public function redirect($url) { $this->target = $url; }
	};
	$app->input = $app;
	$plugin = (new ReflectionClass(plgSystemFlexisystem::class))->newInstanceWithoutConstructor();
	$plugin->extension = 'com_flexicontent';
	$plugin->params = new class { public function get($name, $default) { return $default; } };
	foreach ([
		'view=featured' => null,
		'view=articles&filter[featured]=1' => null,
		'view=articles&filter[featured]=0' => 'view=items',
		'view=articles&filter[featured][]=1' => 'view=items',
		'view=articles&filter[featured]=1&task=article.edit&id=7' => 'task=items.edit&cid=7',
		'view=articles' => 'view=items',
		'view=articles&layout=modal' => null,
	] as $request => $expected) {
		parse_str('option=com_content&' . $request, $app->values);
		$app->target = null;
		$plugin->redirectAdminComContent();
		if ($app->target !== ($expected ? 'index.php?option=com_flexicontent&' . $expected : null)) {
			throw new RuntimeException('Unexpected redirect for ' . $request);
		}
	}
	echo "Featured list, modal and article redirects passed\n";
}
