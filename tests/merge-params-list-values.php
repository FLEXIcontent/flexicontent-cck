<?php
/**
 * Run the real FCModelAdmin::maintainDbData(), which merges the posted parameters of the type, item and category forms
 * into the stored parameters: a posted list of values (a multi-select) must replace the stored list as a whole.
 */
set_error_handler(static function ($severity, $message, $file, $line) {
	throw new ErrorException($message, 0, $severity, $file, $line);
});

$source = file_get_contents(__DIR__ . '/../admin/models/base/base.php');
if (!preg_match('/\tprotected function maintainDbData\(.*?\R\t\}\R/s', $source, $match)) throw new RuntimeException('maintainDbData() not found');
eval('class merge_under_test { ' . str_replace('protected function maintainDbData', 'public function maintainDbData', $match[0]) . '}');

$model = new merge_under_test;
$merge = static function ($stored, $posted) use ($model) {
	try
	{
		// The model passes the stored parameters as a Registry, which is read and written like an array
		return $model->maintainDbData(new ArrayObject($stored), $posted)->getArrayCopy();
	}
	catch (ErrorException $e)
	{
		throw new RuntimeException('Merging ' . json_encode($posted) . ' into ' . json_encode($stored) . ' raised: ' . $e->getMessage());
	}
};
$same = static function ($result, $expected, $what) {
	if ($result !== $expected) throw new RuntimeException($what . ': got ' . json_encode($result) . ', expected ' . json_encode($expected));
};

// An option was deselected: the list became shorter
$same($merge(['allowed_ilayouts' => ['grid', 'table']], ['allowed_ilayouts' => ['grid']]), ['allowed_ilayouts' => ['grid']], 'The last option of a multi-select was deselected');
$same($merge(['allowed_ilayouts' => ['faq', 'grid', 'table']], ['allowed_ilayouts' => ['grid', 'table']]), ['allowed_ilayouts' => ['grid', 'table']], 'The first option of a multi-select was deselected');
$same($merge(['allowed_ilayouts' => ['grid', 'gone']], ['allowed_ilayouts' => ['grid']]), ['allowed_ilayouts' => ['grid']], 'A name of a missing template was deselected');

// Same length, longer, nothing stored yet
$same($merge(['list' => ['a', 'b']], ['list' => ['b', 'c']]), ['list' => ['b', 'c']], 'A list of the same length');
$same($merge(['list' => ['a']], ['list' => ['a', 'b', 'c']]), ['list' => ['a', 'b', 'c']], 'A longer list');
$same($merge(['list' => ''], ['list' => ['a', 'b']]), ['list' => ['a', 'b']], 'A list over an empty stored value');
$same($merge(['list' => null], ['list' => ['a', 'b']]), ['list' => ['a', 'b']], 'A list over no stored value');

// The stored value is a string with a separator (older records): it must become the posted list, not get single bytes overwritten
$same($merge(['allowed_ilayouts' => 'grid|table'], ['allowed_ilayouts' => ['grid', 'table']]), ['allowed_ilayouts' => ['grid', 'table']], 'A list over a stored string');

// Everything else works as before: a value replaces, an empty string clears, false keeps the stored value, a stored false is cleared
$same(
	$merge(['a' => '1', 'b' => '2', 'c' => '3', 'd' => false, 'list' => ['x', 'y']], ['a' => 'new', 'b' => '', 'c' => false, 'd' => false, 'list' => false]),
	['a' => 'new', 'b' => '', 'c' => '3', 'd' => '', 'list' => ['x', 'y']],
	'Plain values'
);
$same($merge(['list' => ['x', 'y']], ['list' => '']), ['list' => ''], 'A multi-select with nothing selected');

// A group of named values is still merged name by name
$same(
	$merge(['group' => ['one' => '1', 'two' => '2', 'list' => ['x', 'y']]], ['group' => ['one' => 'new', 'two' => false, 'list' => ['x']]]),
	['group' => ['one' => 'new', 'two' => '2', 'list' => ['x']]],
	'A group of named values'
);

echo "PASS: a posted list of values replaces the stored list in the parameters merge\n";
