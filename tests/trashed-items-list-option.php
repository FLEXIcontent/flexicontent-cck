<?php
/**
 * Lists of the site, option "Trashed items": Hide leaves trashed items out for everybody, also for their owner, Show lists them
 * (to users who may see items in any state), and Hide is the default. The option worked the wrong way round, so it has a new name and the values that
 * sites stored for the old one are not read. Runs the real lines of the three list models.
 *
 *   php tests/trashed-items-list-option.php
 */
error_reporting(E_ALL);
$root = dirname(__DIR__);
$failed = 0; $count = 0;
$same = static function ($expected, $actual, $what) use (&$failed, &$count) {
	$count++;
	if ($expected === $actual) return;
	$failed++;
	echo 'FAILED: ' . $what . "\n  expected " . json_encode($expected) . "\n  found    " . json_encode($actual) . "\n";
};
$params = new class { public $v = array(); public function get($name, $default = null) { return $this->v[$name] ?? $default; } };

foreach (array('site/models/category.php' => 2, 'site/models/favourites.php' => 1, 'site/models/tags.php' => 1) as $file => $times)
{
	$code = str_replace("\r", '', file_get_contents($root . '/' . $file));
	$same($times, preg_match_all('/^\t\t\$show_trashed = .*$/m', $code, $reads), "$file: reads of the option");
	$same($times, preg_match_all('/^\t\tif \(!\$ignoreState \|\| !\$show_trashed\)\n\t\t\{\n\t\t\t\$where \.= \' AND \( i\.state <> -2\)\';\n\t\t\}$/m', $code, $uses), "$file: uses of the option");
	$same(0, preg_match_all('/^\t\t\t\$where \.= \$show_trashed /m', $code), "$file: no use that only users with the permission reach");
	// The exception for owned items comes first and the rule for trashed items is outside its branch, so it holds for owners too
	$same($times, preg_match_all('/\$where \.= \' AND \( i\.state IN \(1, -5\) \' \. \$OR_isOwner \. \'\)\';.*?\n\t\t\}\n\n\t\t\/\/ Trashed items[^\n]*\n[^\n]*\n\t\tif \(!\$ignoreState \|\| !\$show_trashed\)/s', $code), "$file: the rule follows the owner exception, outside its branch");
	$same(0, substr_count($code, "get('show_trashed'"), "$file: the old option is not read");

	foreach ($reads[0] as $i => $read)
	{
		$where = static function ($stored, $ignoreState = true) use ($params, $read, $uses, $i) {
			$run = new class { public $_params; public function run($read, $use, $ignoreState) { $where = ''; eval($read . $use); return $where; } };
			$run->_params = $params; $params->v = $stored;
			return trim($run->run(trim($read), trim($uses[0][$i]), $ignoreState));
		};
		$same('AND ( i.state <> -2)', $where(array()), "$file #$i: nothing stored, trashed items are left out");
		$same('AND ( i.state <> -2)', $where(array('show_trashed_items' => '0')), "$file #$i: Hide");
		$same('', $where(array('show_trashed_items' => '1')), "$file #$i: Show");
		$same('AND ( i.state <> -2)', $where(array('show_trashed' => '1')), "$file #$i: a value of the old option does not show them");
		$same('AND ( i.state <> -2)', $where(array('show_trashed' => '0')), "$file #$i: nor does the other one");
		// A user without the permission to list items in any state, the owner of a trashed item included, never gets them
		$same('AND ( i.state <> -2)', $where(array(), false), "$file #$i: no permission, nothing stored");
		$same('AND ( i.state <> -2)', $where(array('show_trashed_items' => '0'), false), "$file #$i: no permission, Hide");
		$same('AND ( i.state <> -2)', $where(array('show_trashed_items' => '1'), false), "$file #$i: no permission, Show");
	}
}

// The forms offer the option under the new name, Hide first, and the configuration starts with Hide
$forms = array('admin/config.xml' => '0', 'admin/models/forms/category.xml' => '');
foreach (array('author', 'default', 'favs', 'mcats', 'myitems', 'tags') as $layout) $forms["site/views/category/tmpl/$layout.xml"] = '';
foreach ($forms as $file => $default)
{
	$xml = simplexml_load_file($root . '/' . $file);
	$same(0, count($xml->xpath('//field[@name="show_trashed"]')), "$file: no field of the old name");
	$fields = $xml->xpath('//field[@name="show_trashed_items"]');
	$same(1, count($fields), "$file: the field");
	if (!$fields) continue;
	$same($default, (string) $fields[0]['default'], "$file: default");
	$options = array();
	foreach ($fields[0]->option as $option) $options[(string) $option['value']] = (string) $option;
	$same('FLEXI_HIDE', $options['0'] ?? null, "$file: 0 is Hide");
	$same('FLEXI_SHOW', $options['1'] ?? null, "$file: 1 is Show");
}

echo $failed ? "$failed of $count checks failed\n" : "trashed-items-list-option: $count checks passed\n";
exit($failed ? 1 : 0);
