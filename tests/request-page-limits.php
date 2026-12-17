<?php
// Test the configured public page size, independent of Joomla's global configuration.
define('_JEXEC', 1);
require dirname(__DIR__) . '/site/classes/helpers/html.php';

$params = new class {
	public $values = [];
	function get($name, $default = null) { return $this->values[$name] ?? $default; }
};
$input = new class {
	public $limit;
	function getInt($key, $fallback) { return $this->limit; }
	function set($key, $value) { $this->limit = $value; }
};
foreach ([
	[[], 5000, false, 0, 200],
	[[], 0, false, 0, 200],
	[[], -9, false, 0, 200],
	[[], 0, true, 0, 0],
	[[], -2, true, 0, -2],
	[['limit_options'=>'5, 12, 48'], 48, false, 0, 48],
	[['limit_options'=>'5, 12, 48'], 49, true, 0, 48],
	[['limit_options'=>'5, 12, 48'], 17, true, 0, 17],
	[['limit_options'=>'', 'limit'=>750], 800, true, 0, 750],
	[['limit_options'=>'0'], 999, false, 0, 200],
	[['feed_limit'=>800], 1000, true, 0, 800],
	[['limit_before_search_filt'=>600], 601, true, 0, 600],
	[[], 1200, true, 5000, 1200],
	[['limit'=>6000], 7000, true, 5000, 5000],
] as [$values, $requested, $category, $export, $expected])
{
	$params->values = $values;
	$input->limit = $requested;
	$result = flexicontent_html::getRequestLimit($params, $input, $category, $export);
	if ($result !== $expected || $input->limit !== $expected)
	{
		throw new RuntimeException("Request $requested returned $result, expected $expected");
	}
}

foreach (['category', 'tags', 'favourites'] as $model)
{
	$source = file_get_contents(dirname(__DIR__) . '/site/models/' . $model . '.php');
	if (!str_contains($source, 'flexicontent_html::getRequestLimit(') || str_contains($source, "UserState('use_limit_before_search_filt'"))
	{
		throw new RuntimeException("Check request-only limits in $model");
	}
}
echo "Request page limits passed\n";
