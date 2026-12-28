<?php
/**
 * Date field, option "Yes, always save the time as 00:00": the time that is saved is 00:00, also when the editor wrote
 * another one, and the form says so. Runs the real code of the plugin.
 *
 *   php tests/date-always-zero-time.php
 */
namespace Joomla\CMS\Language {
	class Text { public static function _($text) { return $text; } }
}
namespace {
	error_reporting(E_ALL);
	define('_JEXEC', 1);

	$code = str_replace("\r", '', file_get_contents(dirname(__DIR__) . '/plugins/flexicontent_fields/date/date.php'));
	$from = strpos($code, "\t\t\t// Check if dates are allowed to have time part\n");
	$to   = strpos($code, "\t\t\t/**\n\t\t\t * Verify that we have a valid date", (int) $from);
	if (!$from || !$to || !preg_match('/^\tprivate function _customFormat_to_sqlFormat\(.*?^\t\}$/ms', $code, $m)) throw new RuntimeException('The code of the date field was not found');

	eval('final class DateSave { ' . $m[0] . '
		public function run($value, $date_allowtime, $format = "%Y-%m-%d") {
			$field = (object) array("parameters" => new class($format, $date_allowtime) { private $v; public function __construct($f, $t) { $this->v = array("date_format_form" => $f, "date_allowtime" => $t); }
				public function get($n, $d = null) { return $this->v[$n] ?? $d; } });
			$post = array($value); $n = 0;
			' . substr($code, $from, $to - $from) . '
			return array($post[$n], (bool) $time);
		} }');

	$failed = 0; $count = 0;
	$same = static function ($expected, $actual, $what) use (&$failed, &$count) {
		$count++;
		if ($expected === $actual) return;
		$failed++;
		echo 'FAILED: ' . $what . "\n  expected " . json_encode($expected) . "\n  found    " . json_encode($actual) . "\n";
	};
	$save = new DateSave;

	// Always 00:00: the stored text has no time, and the value counts as one with a time (00:00 in the time zone of the field)
	foreach (array('2026-03-04', '2026-03-04 17:25', '2026-03-04 17:25:40', '2026-03-04 7:05') as $value)
	{
		$same(array('2026-03-04', true), $save->run($value, 2), 'always 00:00: ' . $value);
	}
	$same(array('2026-03-04', true), $save->run('04.03.2026', 2, '%d.%m.%Y'), 'always 00:00: own format');
	$same(array('2026-03-04', true), $save->run('04.03.2026 17:25', 2, '%d.%m.%Y'), 'always 00:00: own format with a time');

	// The other two choices are as before
	$same(array('2026-03-04 17:25', true), $save->run('2026-03-04 17:25', 1), 'time allowed: kept');
	$same(array('2026-03-04 17:25:40', true), $save->run('2026-03-04 17:25:40', 1), 'time allowed: seconds are left to the date parser');
	$same(array('2026-03-04 00:00', false), $save->run('2026-03-04', 1), 'time allowed: none given');
	$same('2026-03-04', $save->run('2026-03-04 17:25', 0)[0], 'no time');

	// The texts say what happens
	$ini = parse_ini_file(dirname(__DIR__) . '/admin/language/en-GB/en-GB.com_flexicontent.ini', false, INI_SCANNER_RAW);
	$same('Yes, always save the time as 00:00', $ini['FLEXI_YES_FORCE_ZERO_TIME'], 'text of the option');
	$same('The time is always saved as 00:00', $ini['FLEXI_DATE_USE_ZERO_TIME_ON_EMPTY'], 'note in the item form');
	$same(1, substr_count($code, "\$date_allowtime === 2 ? 'FLEXI_DATE_USE_ZERO_TIME_ON_EMPTY' : 'FLEXI_DATE_CAN_ENTER_TIME'"), 'the form does not ask for a time');

	echo $failed ? "$failed of $count checks failed\n" : "date-always-zero-time: $count checks passed\n";
	exit($failed ? 1 : 0);
}
