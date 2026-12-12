<?php
/**
 * The quick state button of the comments manager sends a request with format=raw: Joomla loads the controller from
 * controllers/<name>.raw.php for it, so the file must exist and give the whole controller (the tasks of the manager).
 *
 *   php tests/discussion-raw-controller.php
 */
$root = dirname(__DIR__) . '/admin/controllers/';
$checks = 0; $failures = array();
function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }

$raw = is_file($root . 'discussions.raw.php') ? file_get_contents($root . 'discussions.raw.php') : '';

check($raw !== '', 'discussions.raw.php exists, like reviews.raw.php for the reviews');
check(strpos($raw, "'discussions.php'") !== false && preg_match('~^\s*require_once\s~m', $raw) === 1, 'it loads the controller of the manager');
check(!preg_match('~^\s*class\s~m', $raw), 'it does not define the controller a second time');

$main = file_get_contents($root . 'discussions.php');
check(preg_match('~class FlexicontentControllerDiscussions extends FlexicontentControllerBaseAdmin~', $main) === 1, 'the controller of the manager has the class that Joomla looks for');
check(strpos(file_get_contents($root . 'base/baseadmin.php'), 'public function setitemstate()') !== false, 'the base controller has the quick state task');

if ($failures) {
    fwrite(STDERR, count($failures) . ' of ' . $checks . " checks failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo $checks . " checks passed\n";
