<?php
/**
 * A date field stores dates only, and gives values to the database quoted.
 *
 *   php tests/date-value-check.php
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

	eval('namespace Joomla\CMS\Date; final class Date extends \DateTime { public function __construct($d, $tz) { parent::__construct($d, new \DateTimeZone($tz)); } public function toSql() { return $this->format("Y-m-d H:i:s"); } }');
	eval('final class DateSave { public function run($post, $use_ingroup) { $newpost = array(); $new = 0; $time = null; $timezone = "UTC"; $field = (object) array("label" => "Day"); foreach ($post as $n => $v) { '
		. source_part('plugins/flexicontent_fields/date/date.php', "\t\t\t/**\n\t\t\t * Verify that we have a valid date", "\t\t\$post = \$newpost;") . ' return $newpost; } }');
	$save = new DateSave;
	$bad = '1") AS value_id, (SELECT 1) --';
	$same(array('2026-03-04 00:00:00'), $save->run(array('2026-03-04'), 0), 'a date');
	$same(array('2026-03-04 00:00:00'), $save->run(array($bad, '2026-03-04'), 0), 'other text is not stored');
	$same(array(null, '2026-03-04 00:00:00'), $save->run(array($bad, '2026-03-04'), 1), 'in a field group the other rows keep their place');
	$same(array('warning', 'warning'), $app->messages, 'the user is told');
	$index = method_source('plugins/flexicontent_fields/date/date.php', '_prepareForSearchIndexing');
	$same(0, preg_match('/DATE_FORMAT\("%s"|DATE_FORMAT\([\'"]?\s*\.\s*\$v/', $index), 'no value is put into a query unquoted');
	$same(2, preg_match_all('/DATE_FORMAT\(\' \. \$db->quote\(\(string\) \$v\)/', $index), 'both columns quote it');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
