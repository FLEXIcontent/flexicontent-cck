<?php
/**
 * The public tasks of the base controller (favourites, voting, field functions, download quota status,
 * state selector, category URL lookup and tag creation) are called
 * from any page, so the request carries the view of the page's menu item, or of the home page. With an item view
 * the entry point would hand the task to the items controller, which does not have it and refuses the request.
 * Runs the real controller choice of site/flexicontent.php.
 */
$source = file_get_contents(__DIR__ . '/../site/flexicontent.php');

if (!preg_match('~^// CASE 1:.*?\R(if \(.*?)^else\R\{\R\t// CASE 3:~ms', $source, $match)) {
	throw new RuntimeException('Controller choice not found');
}

$choice = $match[1];
define('JPATH_COMPONENT', realpath(__DIR__ . '/../site'));

final class FlexicontentFields
{
	public static function isReviewTask($task) { return in_array($task, array('reviewform', 'storereviewform'), true); }
}

$choose = static function ($view, $task, $format, $controller = '') use ($choice) {
	eval($choice . ' {}');
	return $controller;
};

$failures = 0;
$check = static function ($ok, $label) use (&$failures) {
	if (!$ok) ++$failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
};

foreach (array('dlstatus', 'setitemstate', 'getsefurl', 'addtag', 'ajaxfav', 'ajaxvote', 'call_extfunc') as $task) {
	foreach (array('item', 'category', 'flexicontent', '') as $view) {
		$got = $choose($view, $task, 'raw');
		$check($got === '', 'task ' . $task . ' on a page of view "' . $view . '" reaches the base controller' . ($got === '' ? '' : ', got "' . $got . '"'));
	}
}

$check($choose('item', 'getsefurl', 'html') === '', 'a URL lookup without a raw format reaches the base controller');
$check($choose('item', 'setitemstate', 'raw', 'items') === 'items', 'an explicit state controller is kept');

$check($choose('item', 'addtag', 'raw', 'items') === 'items', 'an explicit controller is kept for tag requests');

// Unchanged: other tasks still follow the view, and a named controller is kept
$check($choose('item', 'somethingelse', 'raw') === 'items', 'another task on an item view still goes to the items controller');
$check($choose('item', '', 'html') === 'items', 'an item page still goes to the items controller');
$check($choose('category', '', 'html') === '', 'a category page has no controller');
$check($choose('item', 'dlstatus', 'raw', 'items') === 'items', 'a request that names the items controller keeps it');

echo $failures ? "\n$failures FAILED\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
