<?php
/**
 * Items module: the item id is the last sort key of the id query, with and without "show found items".
 * Items with equal sort values (same title, same date) then keep one order: none repeats or goes missing
 * at the limit of the module or across its offsets. Random order and the "selected items" order stay as they are.
 *
 * Run: php tests/module-stable-order.php
 */

error_reporting(E_ALL);
set_error_handler(static function ($severity, $message, $file, $line) { throw new ErrorException($message, 0, $severity, $file, $line); });

$source = file_get_contents(dirname(__DIR__) . '/modules/mod_flexicontent/helper.php');
$start  = strpos($source, 'public static function stableOrderBy(');
if ($start === false) throw new RuntimeException('stableOrderBy() not found');
$method = ''; $depth = 0; $opened = false;
foreach (token_get_all('<?php ' . substr($source, $start)) as $token)
{
	if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
	$method .= is_array($token) ? $token[1] : $token;
	if ($token === '{') { $depth++; $opened = true; }
	if ($token === '}' && --$depth === 0 && $opened) break;
}
eval('final class ModuleOrder { ' . $method . ' }');

$count = 0;
foreach (array(
	// Ordinary orders get the id
	array(' ORDER BY i.title ASC', ' ORDER BY i.title ASC, i.id'),
	array(' ORDER BY i.created DESC', ' ORDER BY i.created DESC, i.id'),
	array(' ORDER BY i.featured DESC, i.modified DESC', ' ORDER BY i.featured DESC, i.modified DESC, i.id'),
	array(' ORDER BY rel.catid, rel.ordering ASC', ' ORDER BY rel.catid, rel.ordering ASC, i.id'),
	array(' ORDER BY ISNULL(f.value), f.value ASC', ' ORDER BY ISNULL(f.value), f.value ASC, i.id'),
	// Already unique, random, or no order at all: unchanged
	array(' ORDER BY i.id DESC', ' ORDER BY i.id DESC'),
	array(' ORDER BY i.title ASC, i.id DESC', ' ORDER BY i.title ASC, i.id DESC'),
	array(' ORDER BY RAND()', ' ORDER BY RAND()'),
	array(' ORDER BY RAND(123456)', ' ORDER BY RAND(123456)'),
	array(' ORDER BY i.featured DESC, RAND()', ' ORDER BY i.featured DESC, RAND()'),
	array('', ''),
	array('  ', '  '),
	array(null, ''),
) as $case)
{
	$got = ModuleOrder::stableOrderBy($case[0]);
	if ($got !== $case[1]) throw new RuntimeException('Order ' . json_encode($case[0]) . ' became ' . json_encode($got));
	$count++;
}

// The id query: the selected items keep their own order, everything else goes through stableOrderBy(),
// and the choice no longer depends on the totals
$from = strpos($source, '$idOrder = ');
$query = substr($source, $from, strpos($source, ';', $from) - $from);
if (strpos($query, "' ORDER BY FIELD(i.id, '. \$items .')' : self::stableOrderBy(\$orderby)") === false)
{
	throw new RuntimeException('The item id query does not use stableOrderBy()');
}
if (strpos($source, '. $idOrder;') === false || strpos($source, '$idFrom, $idOrder, $offset_items') === false)
{
	throw new RuntimeException('The item id queries must share the same order');
}
if (preg_match('/\$totals\s*!==\s*null[^\n]*i\.id\'/', $query))
{
	throw new RuntimeException('The last sort key still depends on "show found items"');
}

echo $count . " module order checks passed\n";
