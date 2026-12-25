<?php
/**
 * CSV files of the backend (items, App manager, report of a tag import): a cell that a spreadsheet would run as a formula is
 * marked as text, and the import tool reads the exported value back unchanged. Runs the real code.
 *
 *   php tests/backend-csv-cells.php
 */
namespace Joomla\CMS\MVC\View { class HtmlView {} }
namespace Joomla\CMS\MVC\Model { class ListModel {} }
namespace Joomla\CMS { class Factory { public static function getApplication() { return null; } } }
namespace {
	define('_JEXEC', 1);
	define('JPATH_ROOT', dirname(__DIR__));
	require JPATH_ROOT . '/admin/views/items/view.csv.php';
	require JPATH_ROOT . '/admin/models/appsman.php';

	$source = function ($file) { return str_replace("\r\n", "\n", file_get_contents(JPATH_ROOT . '/' . $file)); };
	$cut    = function ($file, $pattern) use ($source) {
		if (!preg_match($pattern, $source($file), $match)) throw new RuntimeException("$file: the code was not found");
		return $match[1];
	};
	eval('class Utilities { ' . $cut('site/classes/helpers/flexiutilities.php', '~\n(\tstatic function csvstring_to_array\(.*?\n\t\}\n)~s') . '}');
	// Everything that the import does with the cells before it reads the header row
	$import = str_replace(array('FLEXIUtilities::', 'file_get_contents($csvfile)'), array('Utilities::', '$file'),
		$cut('admin/controllers/import.php', '~\n(\s*\$contents = FLEXIUtilities::csvstring_to_array.*?)\n\s*// Basic error checking~s'));
	eval($cut('admin/views/tags/tmpl/import_report.php', '~\n(\$csv_row = static function.*?\n\};)~s'));

	$failures = array(); $checks = 0;
	$check = function ($ok, $what) use (&$failures, &$checks) { $checks++; if (!$ok) $failures[] = $what; };

	$cells = array('=1+1' => "'=1+1", "+cmd|' /C calc'!A0" => "'+cmd|' /C calc'!A0", '-2+3' => "'-2+3", '@SUM(1+1)' => "'@SUM(1+1)", "\t=1+1" => "'\t=1+1", '- list entry' => "'- list entry",
		'+886 2 1234' => "'+886 2 1234", '=A1,"x"' => "'=A1,\"x\"", '-5' => '-5', '-12.50' => '-12.50', '+306912345678' => '+306912345678', '0' => '0', '' => '', 'Plain text' => 'Plain text',
		"'quoted'" => "'quoted'", 'a=b' => 'a=b', '[-link-]=https://x.example' => '[-link-]=https://x.example', '日本' => '日本');

	$encode = new ReflectionMethod('FlexicontentViewItems', '_encodeCSVField');
	$encode->setAccessible(true);
	$view   = (new ReflectionClass('FlexicontentViewItems'))->newInstanceWithoutConstructor();
	$model  = (new ReflectionClass('FlexicontentModelAppsman'))->newInstanceWithoutConstructor();
	$unquote = function ($cell) { return $cell !== '' && $cell[0] === '"' ? str_replace('""', '"', substr($cell, 1, -1)) : $cell; };

	foreach ($cells as $value => $expected)
	{
		$value = (string) $value;

		foreach (array(array(',', "\n"), array('~~', "\n~~")) as list($field_sep, $record_sep))
		{
			$got = $encode->invoke($view, $value, $field_sep, $record_sep);
			$check($unquote($got) === $expected, 'items: ' . json_encode($value) . ' is written as ' . json_encode($got));
			$file = 'title' . $field_sep . 'text' . $record_sep . $got . $field_sep . $encode->invoke($view, 'x', $field_sep, $record_sep);
			$conf = array('fc_csv_escaped' => 1, 'field_separator' => $field_sep, 'enclosure_char' => $field_sep === ',' ? '"' : '', 'record_separator' => $record_sep);
			ob_start();
			eval($import);
			ob_end_clean();
			$check($contents === array(array('title', 'text'), array($value, 'x')), 'import: ' . json_encode($value) . ' is read as ' . json_encode($contents));
		}

		$check(str_getcsv($csv_row(array('7', $value)), ',', '"', '\\') === array('7', $expected), 'tag report: ' . json_encode($value));
		$rows = explode("\n", $model->create_CSV_file(array(array('id' => '5', 'title' => $value, 'note' => null)), '#__categories', 'id'));
		$check(str_getcsv($rows[1], ',', '"', '\\') === array('5', $expected, ''), 'App manager: ' . json_encode($value) . ' is written as ' . $rows[1]);
	}

	// Both unmarked external input and an explicitly selected FLEXIcontent item export preserve real apostrophes.
	foreach (array("'-Alice", "''-Alice", "'=name", "'+3", "'@home", "'quoted'", "'", "'\ttext") as $literal)
	{
		foreach (array(0, 1) as $exported)
		{
			$conf = array('fc_csv_escaped' => $exported, 'field_separator' => ',', 'enclosure_char' => '"', 'record_separator' => "\n");
			$file = "\xEF\xBB\xBFtitle,text\n" . ($exported ? $encode->invoke($view, $literal) : $literal) . ',x';
			ob_start();
			eval($import);
			ob_end_clean();
			$check($contents[1] === array($literal, 'x'), 'literal apostrophe, mode ' . $exported . ': ' . json_encode($literal));
		}
	}

	// The same bytes can come from another program, there the apostrophe belongs to the text. Only the user knows the source of the file
	$check(preg_match('/id="fc_csv_escaped"[^>]*\schecked\b/', file_get_contents(dirname(__DIR__) . '/admin/views/import/tmpl/import.php')) === 0, 'the option for exports of FLEXIcontent is off by default');

	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "backend-csv-cells: $checks checks passed\n";
}
