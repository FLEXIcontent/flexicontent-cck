<?php
/**
 * Up to 5.5 the saved heights of form elements were not used unless the core LESS files were recompiled. The update
 * forgets them when they are the old defaults, that nobody chose. Runs the real method of the installer.
 *
 * Run: php tests/old-default-heights-update.php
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
	$start  = strpos($source, 'private function _forgetOldDefaultHeights(');
	if ($start === false) throw new \RuntimeException('_forgetOldDefaultHeights() not found');
	$code = substr($source, $start);
	$code2 = substr($source, strpos($source, 'private function _hasOldDefaultHeights('));
	eval('class Heights { public function run() { $this->_forgetOldDefaultHeights(); } public function isOld($file) { return $this->_hasOldDefaultHeights($file); } '
		. substr($code, 0, strpos($code, "\n\t}\n") + 3) . substr($code2, 0, strpos($code2, "\n\t}\n") + 3) . '}');

	$postflight = substr($source, strpos($source, 'function postflight('));
	$preflight  = substr($source, strpos($source, 'function preflight('));
	if (!preg_match('/if \(\$this->oldDefaultHeights\)\s*\{\s*\$this->_forgetOldDefaultHeights\(/', $postflight)
		|| strpos(substr($preflight, 0, strpos($preflight, "\n\t}\n")), "\$this->oldDefaultHeights = \$type == 'update' && \$this->_hasOldDefaultHeights(") === false)
	{
		throw new \RuntimeException('The update does not call it');
	}

	// Only the files of 5.5 and older have the old defaults: installing the same version again keeps the chosen heights
	$old_config = tempnam(sys_get_temp_dir(), 'fch');
	file_put_contents($old_config, '<field name="form-inp-height" type="number" cssprep="less" hint="" default="36" label="X" />');
	$is_old = array((new Heights)->isOld($old_config), (new Heights)->isOld(dirname(__DIR__) . '/admin/config.xml'), (new Heights)->isOld($old_config . '.missing'));
	unlink($old_config);
	if ($is_old !== array(true, false, false)) throw new \RuntimeException('The old defaults are not recognised: ' . json_encode($is_old));

	$run = static function ($params) {
		Factory::$db = new class implements \Joomla\Database\DatabaseInterface {
			public $params, $sql, $writes = 0;
			public function quote($text) { return "'" . $text . "'"; }
			public function setQuery($sql) { $this->sql = $sql; return $this; }
			public function loadResult() { return $this->params; }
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
		(new Heights)->run();
		return array(Factory::$db->params, Factory::$db->writes);
	};

	$old   = '"form-inp-height":"36","ctrls-inp-height":"36","filts-inp-height":"36","fcman-inp-height":"32"';
	$cases = array(
		'old defaults'           => array('{"a":{},' . $old . ',"recompile_core_less":"0"}', '{"a":{},"recompile_core_less":"0"}'),
		'no LESS option'         => array('{' . $old . '}', '{}'),
		'the site recompiles'    => array('{' . $old . ',"recompile_core_less":"1"}', null),
		'one height was chosen'  => array(str_replace('"fcman-inp-height":"32"', '"fcman-inp-height":"40"', '{' . $old . '}'), null),
		'never saved'            => array('{"a":"b"}', null),
		'not all of them stored' => array('{"form-inp-height":"36"}', null),
		'empty'                  => array('', null),
	);

	foreach ($cases as $label => $case)
	{
		$expected = $case[1] === null ? array($case[0], 0) : array($case[1], 1);
		if ($run($case[0]) !== $expected) throw new \RuntimeException($label . ': ' . var_export($run($case[0]), true));
	}

	echo 'Old default heights on update passed (' . count($cases) . " checks)\n";
}
