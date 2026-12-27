<?php
/**
 * Tags that were removed must not come back when the item form is opened.
 *
 *   php tests/removed-tags-return.php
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

	// The form adds the Joomla tags of the article only to the current version
	$code = source_part('admin/models/parentclassitem.php', "\t\t\tif (\$task === 'edit' && \$option === 'com_flexicontent'", "\n");
	if (!preg_match("/if \((\\\$task === 'edit' && \\\$option === 'com_flexicontent'.*)\)$/", $code, $m)) throw new \RuntimeException('The condition is missing');
	$merges = eval('return static function ($use_versioning, $version, $current_version, $task = "edit", $option = "com_flexicontent") { return (bool) (' . $m[1] . '); };');
	$same(array(true, true, true), array($merges(1, 0, 4), $merges(1, 4, 4), $merges(0, 2, 4)), 'the current version');
	$same(array(false, false), array($merges(1, 3, 4), $merges(1, 5, 4)), 'an older version, or one that waits for approval');

	// The batch tool sets the Joomla tags too, if the tags change
	$block = source_part('admin/models/items.php', "\t\t\tif (array_diff(\$currentTags, \$tags_final)", "\n\t\t}\n");
	eval('final class BatchTags { public $calls = array(); public function getItemModel() { return $this; } public function saveJTagsAssignments(...$a) { $this->calls[] = $a; }
		public function run($currentTags, $tags_final) { $this->calls = array(); $itemid = 7; ' . $block . ' return $this->calls; } }');
	$batch = new BatchTags;
	$same(array(array(array(2), 7, false)), $batch->run(array(1, 2), array(2)), 'a tag is removed');
	$same(array(array(array(1, 2, 3), 7, false)), $batch->run(array(1, 2), array(1, 2, 3)), 'a tag is added');
	$same(array(), $batch->run(array(1, 2), array(2, 1)), 'nothing changes');
	$same(1, substr_count(method_source('admin/models/items.php', 'copyitems'), '->saveJTagsAssignments($tags_final, $newId, false);'), 'a copied item gets them too');

	echo $failed ? "$failed of $count checks failed\n" : "$count checks passed\n";
	exit($failed ? 1 : 0);
}
