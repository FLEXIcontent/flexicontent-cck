<?php
/**
 * The AJAX addresses of the reviews and of the comments are the root of the site with a query, without 'index.php':
 * some sites redirect 'index.php' to '/', and a redirect turns a POST request into GET, without its data.
 *
 *   php tests/ajax-urls-no-index.php
 */

$root     = dirname(__DIR__);
$checks   = 0;
$failures = array();

function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }

foreach (array('site/assets/js/fcvote.js', 'plugins/flexicontent_fields/discussion/js/discussion.js', 'plugins/flexicontent_fields/discussion/discussion.php') as $file)
{
	$source = file_get_contents($root . '/' . $file);

	check(!preg_match("~['\"]/?index\\.php\\?option=com_flexicontent~", $source), $file . ': no AJAX address with index.php');
	check(strpos($source, "?option=com_flexicontent") !== false, $file . ': the AJAX addresses are the root of the site with a query');
}

// Every POST of the reviews uses one of these addresses
$fcvote = file_get_contents($root . '/site/assets/js/fcvote.js');
check(substr_count($fcvote, "method: 'POST'") === 7, 'the 7 POST requests of the reviews are known');
check(substr_count($fcvote, "'?option=com_flexicontent") === 12, 'the 12 AJAX addresses of the reviews');

echo $failures ? "FAILED:\n - " . implode("\n - ", $failures) . "\n" : '';
echo "$checks checks " . ($failures ? count($failures) . ' failed' : 'passed') . "\n";
exit($failures ? 1 : 0);
