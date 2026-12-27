<?php
/**
 * The posted data of a refused save are shown again in the form of the same item only, never in the form of another one.
 *
 *   php tests/refused-save-form-data.php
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

	eval('final class RefusedController { public $option = "com_flexicontent"; public $record_name = "item";' . method_source('admin/controllers/items.php', '_keepFormData') . ' public function keep(...$a) { $this->_keepFormData(...$a); } }
		final class RefusedModel { public $option = "com_flexicontent"; public $_id; public function getName() { return "item"; }' . method_source('admin/models/parentclassitem.php', 'clearFormData') . method_source('admin/models/parentclassitem.php', 'dropOtherFormData') . '}');
	$controller = new RefusedController; $model = new RefusedModel;
	$opened = static function ($id, $typeid = 0) use ($app, $model) {
		$model->_id = $id; $app->input = array('typeid' => $typeid);
		$model->dropOtherFormData();
		$p = 'com_flexicontent.edit.item.';
		return array($app->getUserState($p . 'data')['title'] ?? null, (bool) $app->getUserState($p . 'custom'), (bool) $app->getUserState($p . 'unique_tmp_itemid'));
	};
	$keep = static function ($form_id, $data) use ($controller) { $controller->keep($form_id, $data + array('title' => 'typed', 'type_id' => 1), array('f' => 'x'), array(), 'tmp'); };

	$keep(7, array('id' => 7));  $same(array('typed', true, true), $opened(7), 'the same item');
	$same(array(null, false, false), $opened(8), 'another item');
	$keep(7, array('id' => 7));  $same(array(null, false, false), $opened(0), 'a new item');
	$keep(0, array('id' => 0));  $same(array('typed', true, true), $opened(0, 1), 'a new item of the same type');
	$same(array(null, false, false), $opened(0, 2), 'a new item of another type');
	$keep(7, array('id' => 0));  $same(array('typed', true, true), $opened(7), 'save as copy: the form of the copied item is shown again');
	$app->setUserState('com_flexicontent.edit.item.data', array('id' => 7, 'title' => 'typed')); $same('typed', $opened(7)[0], 'data stored by other code, without the id of the form');
	$app->state = array(); $same(array(null, false, false), $opened(7), 'nothing was refused');

	$items = str_replace("\r", '', file_get_contents(dirname(__DIR__) . '/admin/controllers/items.php'));
	$same(0, preg_match_all("/setUserState\([^;]*edit\.(?:item|' \. \\\$this->view \. ')\.(?:data|custom)/", $items), 'every refusal uses the same method');
	$same(true, substr_count($items, '->_keepFormData($form_id, ') >= 4, 'with the id of the form');
	$same(true, strpos(method_source('admin/controllers/items.php', 'cancel'), 'clearFormData()') !== false, 'cancel gives the data up');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
