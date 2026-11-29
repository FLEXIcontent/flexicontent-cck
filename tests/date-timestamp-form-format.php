<?php
/** Run the Date field's real format conversion for the timestamp that the item form shows. */
$source = file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/date/date.php');
if (!preg_match('/public static function strftimeToDateFormat\(\$format\)\s*\{.*?\R\t\}\R/s', $source, $method)) throw new RuntimeException('Missing format conversion');
eval('final class DateFormatFixture { ' . $method[0] . ' }');

// The stored value and the "now" value of a timestamp field are both printed with the converted format
if (!preg_match('/\$ts_format = self::strftimeToDateFormat\(\$dateformat \. \$timeformat\);/', $source)) throw new RuntimeException('The stored timestamp does not use the conversion');
if (!preg_match('/fcfield_timestamp_value_existing[^\n]+HTMLHelper::_\(\'date\', \$value, \$(\w+),/', $source, $used) || $used[1] !== 'ts_format') throw new RuntimeException('The stored timestamp is not printed with the converted format');
if (!preg_match('/\$date_now->format\(\s*self::strftimeToDateFormat\(/', $source)) throw new RuntimeException('The current time of a timestamp field does not use the conversion');

$stored = new DateTime('2026-11-29 14:05:09', new DateTimeZone('UTC'));   // a Sunday
foreach ([
	['%Y-%m-%d', ' %H:%M', '2026-11-29 14:05'],
	['%Y-%m-%d', '', '2026-11-29'],
	['%d/%m/%Y', ' 00:00', '29/11/2026 00:00'],
	['%d.%m.%y', ' %H:%M', '29.11.26 14:05'],
	['%e %B %Y', ' %H:%M', '29 November 2026 14:05'],
	['%d %b %Y', ' %H:%M', '29 Nov 2026 14:05'],
	// A weekday: without a real conversion "%A" was printed as AM / PM
	['%A, %d %B %Y', ' %H:%M', 'Sunday, 29 November 2026 14:05'],
	['%a %e %h', '', 'Sun 29 Nov'],
	// Text in the format is printed as it is, it is not read as date() letters
	['%Y-%m-%d at', ' %H:%M', '2026-11-29 at 14:05'],
	['Day %d of %B', '', 'Day 29 of November'],
	['%Y\\%m', '', '2026\\11'],
	// 12-hour clock, seconds, a literal percent sign
	['%I:%M:%S %p', '', '02:05:09 PM'],
	['%l.%M %P', '', '2.05 pm'],
	['100%% %Y', '', '100% 2026'],
	// A conversion that date() has no letter for stays as it was written
	['%C %Y', '', '%C 2026'],
] as [$dateformat, $timeformat, $expected])
{
	$shown = $stored->format(DateFormatFixture::strftimeToDateFormat($dateformat . $timeformat));
	if ($shown !== $expected) throw new RuntimeException($dateformat . $timeformat . ' shows ' . $shown . ' instead of ' . $expected);
}
echo "PASS: the item form shows a timestamp in the field's date format, also with a weekday or text in the format\n";
