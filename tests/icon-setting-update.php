<?php
/**
 * The option 'loadfw_icomoon_css' was replaced by 'loadfw_icons', whose default is to load Font Awesome. The update keeps
 * the choice of the site: one that had no icon font does not get it on every page. Runs the real method of the installer.
 *
 * Run: php tests/icon-setting-update.php
 */

namespace Joomla\Database {
	interface DatabaseInterface {}
}

namespace Joomla\CMS {
	class Factory
	{
		public static $db;
		public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; }
	}
}

namespace {
	use Joomla\CMS\Factory;

	$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/script.php'));
	$start  = strpos($source, 'private function _adoptIconSetting(');
	if ($start === false) throw new \RuntimeException('_adoptIconSetting() not found: the update forgets loadfw_icomoon_css');
	$code = substr($source, $start);
	eval('class IconSetting { public function run() { $this->_adoptIconSetting(); } ' . substr($code, 0, strpos($code, "\n\t}\n") + 3) . '}');

	$postflight = substr($source, strpos($source, 'function postflight('));
	if (!preg_match('/if \(\$type == \'update\'\)\s*\{[^}]*\$this->_adoptIconSetting\(\);/', substr($postflight, 0, strpos($postflight, "\n\t}\n"))))
	{
		throw new \RuntimeException('The update does not call it');
	}

	// The values of the option of today, by their meaning
	$config = simplexml_load_file(dirname(__DIR__) . '/admin/config.xml');
	if ($config->xpath('//field[@name="loadfw_icomoon_css"]')) throw new \RuntimeException('The configuration still has loadfw_icomoon_css');
	$value = static function ($label) use ($config) {
		$option = $config->xpath('//field[@name="loadfw_icons"]/option[. = "' . $label . '"]');
		if (count($option) !== 1) throw new \RuntimeException('loadfw_icons has no option ' . $label);
		return (string) $option[0]['value'];
	};
	$font = $value('FLEXI_ICONS_LOAD_FA');
	$none = $value('FLEXI_ICONS_LOAD_NONE');
	$svg  = $value('FLEXI_ICONS_LOAD_SVG');

	$run = static function ($params) {
		Factory::$db = new class implements \Joomla\Database\DatabaseInterface {
			public $params, $sql, $writes = 0;
			public function quote($text) { return "'" . $text . "'"; }
			public function setQuery($sql) { $this->sql = $sql; return $this; }
			public function loadResult()
			{
				if ($this->sql !== "SELECT params FROM #__extensions WHERE type = 'component' AND element = 'com_flexicontent'")
				{
					throw new \RuntimeException('Unexpected query: ' . $this->sql);
				}
				return $this->params;
			}
			public function execute()
			{
				if (!preg_match("/^UPDATE #__extensions SET params = '(.*)' WHERE type = 'component' AND element = 'com_flexicontent'$/s", $this->sql, $m))
				{
					throw new \RuntimeException('Unexpected query: ' . $this->sql);
				}
				$this->params = $m[1];
				$this->writes++;
			}
		};
		Factory::$db->params = $params;
		(new IconSetting)->run();
		return array(Factory::$db->params, Factory::$db->writes);
	};

	// Up to 5.5: 1 = load icomoon.css in the frontend, 2 = do not load it. Only 1 loaded it, an empty value was the default (2)
	$cases = array(
		'not loaded'                  => array('{"a":{},"loadfw_icomoon_css":"2","b":["1"]}', '{"a":{},"loadfw_icomoon_css":"2","b":["1"],"loadfw_icons":"' . $none . '"}'),
		'loaded'                      => array('{"loadfw_icomoon_css":"1"}', '{"loadfw_icomoon_css":"1","loadfw_icons":"' . $font . '"}'),
		'not loaded, a number'        => array('{"loadfw_icomoon_css":2}', '{"loadfw_icomoon_css":2,"loadfw_icons":"' . $none . '"}'),
		'loaded, a number'            => array('{"loadfw_icomoon_css":1}', '{"loadfw_icomoon_css":1,"loadfw_icons":"' . $font . '"}'),
		'empty value'                 => array('{"loadfw_icomoon_css":""}', '{"loadfw_icomoon_css":"","loadfw_icons":"' . $none . '"}'),
		'the new option has the font' => array('{"loadfw_icomoon_css":"2","loadfw_icons":"' . $font . '"}', null),
		'the new option has no font'  => array('{"loadfw_icomoon_css":"1","loadfw_icons":"' . $none . '"}', null),
		'the new option is SVG'       => array('{"loadfw_icomoon_css":"2","loadfw_icons":"' . $svg . '"}', null),
		'never saved'                 => array('{"a":"b"}', null),
		'no settings'                 => array('{}', null),
		'empty'                       => array('', null),
	);

	foreach ($cases as $label => $case)
	{
		$expected = $case[1] === null ? array($case[0], 0) : array($case[1], 1);
		if ($run($case[0]) !== $expected) throw new \RuntimeException($label . ': ' . var_export($run($case[0]), true));

		// The next update changes nothing
		if ($run($expected[0]) !== array($expected[0], 0)) throw new \RuntimeException($label . ': changed again by the next update');
	}

	echo 'Icon setting on update passed (' . count($cases) . " checks)\n";
}
