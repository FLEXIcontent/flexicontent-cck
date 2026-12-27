<?php
/**
 * A copied item gets its own copy of the images folder, a translation that uses the folder of the original does not.
 *
 *   php tests/copied-item-images.php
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

	define('JPATH_SITE', sys_get_temp_dir() . '/fc-copied-images-' . bin2hex(random_bytes(6)));
	eval('final class Path { public static function clean($p) { return rtrim(str_replace("\\\\", "/", $p), "/") . "/"; } }
		final class Folder { public static $fail = false; public static function copy($from, $to) { if (self::$fail) throw new \RuntimeException("disk full"); mkdir($to); foreach (glob("$from/*") as $f) copy($f, $to . "/" . basename($f)); return true; } }
		class_alias("Joomla\\\\CMS\\\\Factory", "Factory");
		final class flexicontent_html { public static function getSiteDefaultLang() { return "en-GB"; } }
		final class flexicontent_db { public static $original = array(); public static function getOriginalContentItemids($items) { foreach ($items as $i) $i->lang_parent_id = self::$original[$i->id] ?? $i->id; } }
		final class ImageField { public static $field_types = array("image");' . method_source('plugins/flexicontent_fields/image/image.php', 'onCopyItemField') . '}');
	mkdir(JPATH_SITE . '/img/item_7_field_3', 0777, true);
	file_put_contents(JPATH_SITE . '/img/item_7_field_3/s_a.jpg', 'picture');
	$handler = new ImageField;
	$copy = static function ($params, $source, $target, $untranslatable = 0) use ($handler) {
		$field = (object) array('id' => 3, 'label' => 'Pictures', 'field_type' => 'image', 'untranslatable' => $untranslatable, 'parameters' => new \Joomla\Registry\Registry($params + array('dir' => 'img')));
		$source = (object) $source; $target = (object) $target;
		$result = $handler->onCopyItemField($field, $source, $target);
		$file = JPATH_SITE . '/img/item_' . $target->id . '_field_3/s_a.jpg';
		return array($result, is_file($file) ? file_get_contents($file) : null);
	};
	$en = array('id' => 7, 'language' => 'en-GB');
	try {
		$same(array(true, 'picture'), $copy(array('image_source' => 1), $en, array('id' => 8, 'language' => 'en-GB', 'is_translation' => false)), 'one folder per item');
		$same(array(true, null), $copy(array('image_source' => 0), $en, array('id' => 9, 'language' => 'en-GB', 'is_translation' => false)), 'pictures of the file manager are shared');
		$same(array(true, null), $copy(array('image_source' => 1), $en, array('id' => 10, 'language' => 'de-DE', 'is_translation' => true), 1), 'a translation uses the folder of the original');
		$same(array(true, 'picture'), $copy(array('image_source' => 1), $en, array('id' => 11, 'language' => 'de-DE', 'is_translation' => true)), 'a translation with its own pictures');
		flexicontent_db::$original = array(20 => 7);
		$same(array(true, 'picture'), $copy(array('image_source' => 1), array('id' => 20, 'language' => 'de-DE'), array('id' => 12, 'language' => 'de-DE', 'is_translation' => false), 1), 'a plain copy of a translation gets the pictures of the original');
		$same(array(true, null), $copy(array('image_source' => 1), array('id' => 30, 'language' => 'en-GB'), array('id' => 13, 'language' => 'en-GB', 'is_translation' => false)), 'an item without pictures');
		Folder::$fail = true;
		$same(array(false, null), $copy(array('image_source' => 1), $en, array('id' => 14, 'language' => 'en-GB', 'is_translation' => false)), 'the copy fails');
		$same(array('warning'), $app->messages, 'and only then the user is told');
	} finally {
		foreach (glob(JPATH_SITE . '/img/*/*') as $f) unlink($f);
		foreach (glob(JPATH_SITE . '/img/*') as $d) rmdir($d);
		rmdir(JPATH_SITE . '/img'); rmdir(JPATH_SITE);
	}

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
