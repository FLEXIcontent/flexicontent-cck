<?php
/**
 * The radio / checkbox filter layout decides whether its "all" option is ticked from the filter's value.
 * A filter without a value (null), or with an empty first value, must not raise a PHP deprecation.
 */

$layout = file_get_contents(dirname(__DIR__) . '/site/layouts/items_list_filters/radio_checkbox.php');

// The real statement of the layout
if (!preg_match('/^\$checked = is_array\(\$value\)\R.*?;/ms', $layout, $match))
{
	throw new RuntimeException('The statement that sets $checked was not found in the radio_checkbox layout');
}

$statement = $match[0];

set_error_handler(static function ($severity, $message, $file, $line) {
	throw new ErrorException($message, 0, $severity, $file, $line);
});

$cases = array(
	'no value'                 => array(null, true),
	'empty text'               => array('', true),
	'a value'                  => array('3', false),
	'zero'                     => array('0', false),
	'empty list'               => array(array(), true),
	'list with an empty value' => array(array(''), true),
	'list with a null value'   => array(array(null), true),
	'empty range'              => array(array(1 => '', 2 => ''), true),
	'range without values'     => array(array(1 => null, 2 => null), true),
	'list with a value'        => array(array('3', '4'), false),
	'range with a start'       => array(array(1 => '10', 2 => ''), false),
	'nested list'              => array(array(array('3')), false),
);

foreach ($cases as $name => list($value, $expected))
{
	$checked = null;

	try
	{
		eval($statement);
	}
	catch (Throwable $e)
	{
		throw new RuntimeException('Filter value "' . $name . '": ' . $e->getMessage());
	}

	if ($checked !== $expected)
	{
		throw new RuntimeException('Filter value "' . $name . '": the "all" option is ' . var_export($checked, true) . ', expected ' . var_export($expected, true));
	}
}

echo 'PASS: the radio / checkbox filter reads ' . count($cases) . " kinds of value without a PHP deprecation\n";
