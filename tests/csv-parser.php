<?php
/** Check the real CSV reader, including that parsing never writes to the response. */
if (PHP_SAPI !== 'cli') exit;

$source = file_get_contents(dirname(__DIR__) . '/site/classes/helpers/flexiutilities.php');
$start = strpos($source, 'static function csvstring_to_array(');
$end = strpos($source, '/**', $start);
if ($start === false || $end === false) throw new RuntimeException('Missing CSV reader');
eval('class CsvProbe { ' . substr($source, $start, $end - $start) . ' }');

$failures = 0;
$check = static function ($ok, $label) use (&$failures) {
	if (!$ok) $failures++;
	echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
};

// CSV: each case is (text, field separator, enclosure, record separator) => expected rows
$cases = array(
	'plain fields and records' => array(array("a,b,c\nd,e,f", ',', '"', "\n"), array(array('a', 'b', 'c'), array('d', 'e', 'f'))),
	'separators, quotes and line breaks inside an enclosed field' => array(array("1,\"x, \"\"y\"\"\nz\",3\n4,5,6\n", ',', '"', "\n"), array(array('1', "x, \"y\"\nz", '3'), array('4', '5', '6'))),
	'empty fields, and a zero after the last separator' => array(array("a,,c\n,,\nx,0", ',', '"', "\n"), array(array('a', '', 'c'), array('', '', ''), array('x', '0'))),
	'separators of several characters' => array(array("a~|b~|c\r\nd~|e~|f\r\n", '~|', '"', "\r\n"), array(array('a', 'b', 'c'), array('d', 'e', 'f'))),
	'the first character of a longer separator alone is ordinary text' => array(array("a~b~|c|d\re\r\nf", '~|', '"', "\r\n"), array(array('a~b', "c|d\re"), array('f'))),
	'tabs and single quotes' => array(array("it's\t'one\ttwo'\tthree", "\t", "'", "\n"), array(array("its\tone", "two\tthree"))),
	'multibyte text' => array(array("Ωmega,\"日本, 語\"\nñ,é", ',', '"', "\n"), array(array('Ωmega', '日本, 語'), array('ñ', 'é'))),
	'a quote that is never closed takes the rest of the text' => array(array("a,\"b,c\nd", ',', '"', "\n"), array(array('a', "b,c\nd"))),
	'Chinese and English' => array(array("\"台中, 植牙\",clinic\r\n牙醫,0\r\n", ',', '"', "\r\n"), array(array("台中, 植牙", "clinic"), array("牙醫", "0"))),
	'trailing empty value' => array(array("a,b,", ',', '"', "\n"), array(array("a", "b", ""))),
	'an empty text' => array(array('', ',', '"', "\n"), array()),
);

foreach ($cases as $label => $case)
{
	ob_start();
	$rows    = CsvProbe::csvstring_to_array(...$case[0]);
	$printed = ob_get_clean();
	$check($rows === $case[1], 'CSV: ' . $label);
	$check($printed === '', 'CSV: ' . $label . ' prints nothing');
}

// A larger text gives the same rows as PHP's own reader
$line = 'Title of the article,"A longer text, with a comma and ""quotes"" inside",2026-12-22,an-alias,12' . "\n";
$rows = CsvProbe::csvstring_to_array(str_repeat($line, 2000));
$check(count($rows) === 2000 && $rows[1999] === str_getcsv(rtrim($line, "\n"), ',', '"', ''), 'CSV: 2,000 records match str_getcsv()');

if ($failures) exit(1);
echo "CSV reader checks passed\n";
