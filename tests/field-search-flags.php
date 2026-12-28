<?php
/** Run the field model's real "dirty" search-flag rules for posted and not posted flags. */
set_error_handler(static function ($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

defined('_JEXEC') || define('_JEXEC', 1);
require __DIR__ . '/../site/classes/helpers/fieldsearch.php';

$source = file_get_contents(__DIR__ . '/../admin/models/field.php');
if (!preg_match('/if \(\$data\[\'id\'\]\)\s*\{.*?\R\t\t\}\R/s', $source, $match)) throw new RuntimeException('Missing dirty flag block');

$bind = static function (array $stored, array $data) use ($match) {
	$record = (object) ($stored + ['issearch' => 0, 'isadvsearch' => 0, 'isadvfilter' => 0, 'published' => 1]);
	$data += ['id' => 5];
	eval($match[0]);
	unset($data['id']);
	return $data;
};

// Core fields such as hits, version and state have no search options in their form, so nothing is posted: keep the stored flags
foreach ([1, 0, -1, 2] as $stored)
{
	if ($bind(['issearch' => $stored, 'isadvsearch' => $stored, 'isadvfilter' => $stored], []) !== []) throw new RuntimeException('A flag that was not posted changed the stored value ' . $stored);
}

// Posted flags: a change becomes "dirty", no change stays as posted, an already dirty flag is not posted again
$cases = [
	[1, '0', -1], [1, 0, -1], [0, '1', 2], [0, 1, 2], [1, '1', '1'], [0, '0', '0'], [-1, '1', null], [2, '0', null],
];
foreach (['issearch', 'isadvsearch', 'isadvfilter'] as $flag)
{
	foreach ($cases as [$stored, $posted, $expected])
	{
		$result = $bind([$flag => $stored], [$flag => $posted]);
		if (($result[$flag] ?? null) !== $expected) throw new RuntimeException($flag . ': stored ' . $stored . ', posted ' . var_export($posted, true) . ' gave ' . var_export($result[$flag] ?? null, true));
	}
}

// Unpublishing a field still turns its active flags off
if ($bind(['issearch' => 1, 'isadvsearch' => 0, 'isadvfilter' => 2], ['published' => 0]) !== ['published' => 0, 'issearch' => -1, 'isadvfilter' => -1]) throw new RuntimeException('Unpublishing does not turn the search flags off');

echo "PASS: field search flags that the form does not post keep their stored value\n";
