<?php
/** Run the Date field's real format conversion for the stored timestamp that the item form shows. */
$source = file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/date/date.php');
if (!preg_match('/\$ts_format = [^\n]+;/', $source, $convert)) throw new RuntimeException('Missing timestamp format conversion');
if (!preg_match('/fcfield_timestamp_value_existing[^\n]+HTMLHelper::_\(\'date\', \$value, \$(\w+),/', $source, $used) || $used[1] !== 'ts_format') throw new RuntimeException('The stored timestamp is not printed with the converted format');

$stored = new DateTime('2026-11-29 14:05:09', new DateTimeZone('UTC'));
foreach ([
	['%Y-%m-%d', ' %H:%M', '2026-11-29 14:05'],
	['%Y-%m-%d', '', '2026-11-29'],
	['%d/%m/%Y', ' 00:00', '29/11/2026 00:00'],
	['%d.%m.%y', ' %H:%M', '29.11.26 14:05'],
	['%e %B %Y', ' %H:%M', '29 November 2026 14:05'],
	['%d %b %Y', ' %H:%M', '29 Nov 2026 14:05'],
] as [$dateformat, $timeformat, $expected])
{
	eval($convert[0]);
	$shown = $stored->format($ts_format);
	if ($shown !== $expected) throw new RuntimeException($dateformat . $timeformat . ' shows ' . $shown . ' instead of ' . $expected);
}
echo "PASS: the item form shows a stored timestamp in the field's date format\n";
