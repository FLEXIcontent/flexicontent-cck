<?php
/**
 * The tag cloud shows the most used tags up to a limit. Tags that are used equally often need a second sort key,
 * otherwise the database is free to pick different ones (and list them in a different order) on each request.
 * Checks the two queries of the real helper.
 */
$source = file_get_contents(__DIR__ . '/../modules/mod_flexitagcloud/helper.php');

$failures = 0;
$check = static function ($ok, $label) use (&$failures) {
	if (!$ok) ++$failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
};

// 1. The query that picks the tags
$check(preg_match('~GROUP BY rel\.tid\'\s*\.\s*\' ORDER BY ([^\']+)\'~', $source, $m) === 1, 'the query that picks the tags is found');
$keys = array_map('trim', explode(',', isset($m[1]) ? $m[1] : ''));
$check(isset($keys[0]) && $keys[0] === 'no DESC', 'most used tags first');
$check(isset($keys[1]) && preg_match('~^(rel\.tid|tag\.id)( ASC)?$~', $keys[1]) === 1, 'equal counts are ordered by the tag id');

// 2. The query that reads the tag data
$check(preg_match('~->where\(\'tag\.id IN \(\'.*?;~s', $source, $m) === 1 && preg_match('~->order\(\'tag\.id( ASC)?\'\)~', $m[0]) === 1, 'the tags are listed in a fixed order');

echo $failures ? "\n$failures FAILED\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
