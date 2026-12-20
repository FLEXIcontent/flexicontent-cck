<?php
// Run the real system plugin with small Joomla doubles.
namespace Joomla\CMS {
	class Factory {
		public static $app;
		public static function getApplication() { return self::$app; }
		public static function getContainer() { return self::$app; }
	}
}
namespace Joomla\CMS\Plugin { class CMSPlugin { public $params; } }
namespace Joomla\CMS\Component {
	class ComponentHelper { public static function getParams($option) { return new \Settings(['phpthumb_sign_legacy_urls' => 0]); } }
}
namespace Joomla\Utilities {
	class ArrayHelper { public static function toInteger($values) { return array_map('intval', $values); } }
}
namespace {
	use Joomla\CMS\Factory;
	define('_JEXEC', 1);
	define('JPATH_ADMINISTRATOR', sys_get_temp_dir() . '/fc-body-' . bin2hex(random_bytes(6)));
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

	class Settings {
		public function __construct(public array $values = []) {}
		public function get($key, $default = null) { return $this->values[$key] ?? $default; }
		public function getCmd($key, $default = '') { return $this->get($key, $default); }
	}
	$app = Factory::$app = new class extends Settings {
		public $input, $html, $reads, $writes, $lookups;
		public function isClient($client) { return $client === 'site'; }
		public function getSession() { return new Settings; }
		public function getBody() { ++$this->reads; return $this->html; }
		public function setBody($html) { ++$this->writes; $this->html = $html; }
		public function setQuery($query) { ++$this->lookups; return $this; }
		public function loadObject() { return (object) ['id'=>5, 'alias'=>'fallback']; }
	};
	$app->values[\Joomla\Database\DatabaseInterface::class] = $app;
	$plugin = new class extends plgSystemFlexisystem {
		public $hits = 0;
		public function __construct() {}
		public function set_cache_control() {}
		public function countHit() { ++$this->hits; }
	};
	$item = ['option'=>'com_flexicontent', 'view'=>'item', 'id'=>12, 'cid'=>8];
	$type = (object) ['item_id'=>12, 'id'=>3, 'alias'=>'article'];
	$fallback = 'item-id-12 item-catid-8 type-id-5 type-alias-fallback ';
	foreach ([
		[$item, $type, [], 'item-id-12 item-catid-8 type-id-3 type-alias-article ', 0],
		[$item, null, [], $fallback, 1],
		[$item, (object) ['item_id'=>11], [], $fallback, 1],
		[['option'=>'another'] + $item, $type, [], $fallback, 1],
		[$item, null, ['body_classes'=>0], '', 0],
		[['view'=>'category', 'cids'=>[3,4], 'authorid'=>9, 'layout'=>'author'], null, [], 'mcats-3 mcats-4 authorid-9 cat-layout-author ', 0],
		[['view'=>'login'], null, [], '', 0],
		[['format'=>'json'] + $item, null, [], '', 0],
	] as $i => [$input, $cached, $params, $expected, $sql]) {
		$plugin->params = new Settings($params);
		$app->input = new Settings($input);
		$app->values['flexicontent.body_type'] = $cached;
		$app->html = '<body class="existing">';
		$app->reads = $app->writes = $app->lookups = $plugin->hits = 0;
		$plugin->onAfterRender();
		if ($app->html !== '<body class="' . $expected . 'existing">' || $app->lookups !== $sql
			|| $app->writes !== (int) !!$expected || $app->reads !== $app->writes || $plugin->hits !== (int) !isset($input['format'])) {
			throw new RuntimeException('Body class case ' . $i . ' failed');
		}
	}
	echo "Body class output, hit handling and lookup counts passed\n";
}
