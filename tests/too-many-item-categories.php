<?php
/**
 * A save with more categories than the user may assign is refused with a message, it must not go on without categories.
 *
 *   php tests/too-many-item-categories.php
 */
namespace {
	error_reporting(E_ALL);
	set_error_handler(static function ($no, $text, $file, $line) { if (error_reporting() & $no) throw new \ErrorException($text, 0, $no, $file, $line); });
	define('_JEXEC', 1);
	defined('DS') || define('DS', DIRECTORY_SEPARATOR);

	/** The source of a method of the component, with its comments */
	function method_source($file, $name)
	{
		$code = str_replace("\r", '', file_get_contents(dirname(__DIR__) . '/' . $file));
		if (!preg_match('/^([ \t]+)(?:[a-z]+ )*function ' . $name . '\(.*?^\1\}$/ms', $code, $m)) throw new \RuntimeException("Missing $name() in $file");
		return $m[0];
	}
	/** A part of the source, from one text up to another one */
	function source_part($file, $from, $to)
	{
		$code = str_replace("\r", '', file_get_contents(dirname(__DIR__) . '/' . $file));
		$a = strpos($code, $from);
		$b = $a === false ? false : strpos($code, $to, $a + strlen($from));
		if ($b === false) throw new \RuntimeException("Missing in $file: $from");
		return substr($code, $a, $b - $a);
	}
	$failed = 0; $count = 0;
	$same = static function ($expected, $actual, $what) use (&$failed, &$count) {
		$count++;
		if ($expected === $actual) return;
		$failed++;
		echo 'FAILED: ' . $what . "\n  expected " . json_encode($expected) . "\n  found    " . json_encode($actual) . "\n";
	};

	/** Doubles of the few Joomla classes that the methods use */
	eval('namespace Joomla\CMS; final class Factory { public static $app; public static $db; public static function getApplication() { return self::$app; }
		public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; } public static function getDate() { return new class { public function toSql() { return gmdate("Y-m-d H:i:s"); } }; } }');
	eval('namespace Joomla\CMS\Language; final class Text { public static function _($t) { return $t; } public static function sprintf($t, ...$a) { return $t . " " . implode(" ", $a); } }');
	eval('namespace Joomla\Registry; class Registry { public $v; public function __construct($v = array()) { $this->v = is_string($v) ? (array) json_decode($v, true) : (array) $v; } public function get($n, $d = null) { return $this->v[$n] ?? $d; } }');
	final class TestUser { public $id = 5; public $levels = array(1); public $may = false; public function get($n) { return $this->$n; } public function authorise($a, $b = null) { return $this->may; } public function getAuthorisedViewLevels() { return $this->levels; } }
	final class TestApp { public $user; public $messages = array(); public $state = array(); public $input = array();
		public function getIdentity() { return $this->user; } public function enqueueMessage($m, $t = '') { $this->messages[] = $t; }
		public function getUserState($k, $d = null) { return $this->state[$k] ?? $d; } public function setUserState($k, $v) { $this->state[$k] = $v; }
		public function getInput() { return $this; } public function getInt($n, $d = 0) { return (int) ($this->input[$n] ?? $d); } public function getLanguage() { return $this; } public function getTag() { return 'en-GB'; } }
	\Joomla\CMS\Factory::$app = $app = new TestApp; $app->user = $user = new TestUser;

	eval('final class ArrayHelper { public static function toInteger($a) { return array_map("intval", array_values((array) $a)); } }
		final class flexicontent_db { public static $limit = 0; public static function getUserConfig($id) { return new \Joomla\Registry\Registry(array("max_cat_assign" => self::$limit)); } }
		class Categories { public $error; public function setError($e) { $this->error = $e; }' . method_source('admin/models/parentclassitem.php', '_prepareCategories') . '
		public function run($item, $data) { $this->error = null; $ok = $this->_prepareCategories($item, $data); return $ok === false ? false : array((int) $data["catid"], $data["categories"]); } }');
	$model = new Categories;
	$item  = (object) array('id' => 7, 'catid' => 9, 'categories' => array(2, 9));
	$new   = (object) array('id' => 0, 'catid' => 0, 'categories' => array());

	flexicontent_db::$limit = 2;
	$same(false, $model->run($item, array('catid' => 9, 'cid' => array(2), 'featured_cid' => array(4))), 'featured categories count too');
	$same(true, strpos((string) $model->error, 'FLEXI_TOO_MANY_ITEM_CATEGORIES') !== false, 'the reason is given');
	$same(array(9, array(2, 9)), $model->run($item, array('catid' => 9, 'cid' => array(2))), 'as many as allowed');

	// The caller stops: nothing after it may run
	eval('final class Caller extends Categories { public function save($item, $data) { ' . source_part('admin/models/parentclassitem.php', "\t\tif (\$this->_prepareCategories(\$item, \$data)", "\t\t// ***\n\t\t// *** Check and process other item DATA") . ' return "stored"; } }');
	$caller = new Caller;
	$same(false, $caller->save($item, array('catid' => 9, 'cid' => array(2, 4))), 'the save is stopped');
	$same('stored', $caller->save($item, array('catid' => 9, 'cid' => array(2))), 'an allowed save goes on');
	$js = file_get_contents(dirname(__DIR__) . '/site/assets/js/validate.js');
	$same(1, preg_match('/jform_featured_cid.*?new Set\(\[\.\.\.values, \.\.\.featured,/s', $js), 'the form counts the featured categories too');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
