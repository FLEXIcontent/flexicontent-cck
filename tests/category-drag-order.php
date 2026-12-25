<?php
/**
 * Dragging a category on a later page of the categories manager keeps the order of the categories on the other pages.
 * Prints the order values with the real code of the layout, moves a row like Joomla's draggable.js and sorts like Joomla's saveorder.
 *
 *   php tests/category-drag-order.php
 */
$source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/admin/views/categories/tmpl/default.php'));
if (!preg_match('~<\?php if \(\$row->canEdit && \$saveOrder\) : \?>.*?<\?php endif; \?>~s', $source, $cell)) throw new RuntimeException('Order cell not found');
$key = preg_match('~\$orderkey = [^\n]*~', $source, $m) ? $m[0] : '';

// Six top categories; B has two children. The second page shows D, E and F
$tree = array('A' => 1, 'B' => 3, 'C' => 9, 'D' => 11, 'E' => 13, 'F' => 15);

$printed = function (array $names) use ($tree, $cell, $key) {
	$values = array();
	$view   = new class { public $ordering; public function run($code, $row) { $saveOrder = true; ob_start(); eval($code); return ob_get_clean(); } };
	$view->ordering = array(1 => $names);

	foreach ($names as $name)
	{
		$row  = (object) array('id' => $name, 'parent_id' => 1, 'lft' => $tree[$name], 'canEdit' => true);
		$html = $view->run($key . ' ?>' . $cell[0], $row);
		if (!preg_match('~name="order\[\]"[^>]* value="(\d+)"~', $html, $m)) throw new RuntimeException('No order value');
		$values[$name] = (int) $m[1];
	}

	return $values;
};

// media/system/js/draggable.js, getOrderData()
$drag = function (array $values, $from, $to) {
	$names = array_keys($values);
	$rows  = array_values($values);
	array_splice($names, $to, 0, array_splice($names, $from, 1));
	array_splice($rows, $to, 0, array_splice($rows, $from, 1));

	if ($from < $to)
	{
		$rows[$to] = $rows[$to - 1];
		for ($i = $from; $i < $to; $i++) $rows[$i]--;
	}
	else
	{
		$rows[$to] = $rows[$to + 1];
		for ($i = $to + 1; $i <= $from; $i++) $rows[$i]++;
	}

	return array_combine($names, $rows);
};

$failures = array();

foreach (array(
	array(array('D', 'E', 'F'), 1, 0, 'ABCEDF'),
	array(array('D', 'E', 'F'), 0, 2, 'ABCEFD'),
	array(array('D', 'E', 'F'), 2, 0, 'ABCFDE'),
	array(array('B', 'D', 'F'), 0, 1, 'ACDBEF'),   // a filtered list
	array(array('A', 'B', 'C', 'D', 'E', 'F'), 4, 1, 'AEBCDF'),
) as list($page, $from, $to, $expected))
{
	$saved = array_merge($tree, $drag($printed($page), $from, $to));
	$ties  = count($saved) !== count(array_unique($saved));
	asort($saved);
	$order = implode('', array_keys($saved));
	if ($order !== $expected || $ties) $failures[] = $page[$from] . ' dragged on the page ' . implode('', $page) . ": $order" . ($ties ? ' with equal positions' : '') . ", expected $expected";
}

if ($failures)
{
	fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
	exit(1);
}

echo "category-drag-order: passed\n";
