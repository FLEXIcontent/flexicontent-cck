<?php
/**
 * Batch copy: the rows of a copy are quoted one at a time and sent in grouped statements.
 * An item with many large values must not need all quoted rows in memory at once.
 *
 * Run: php tests/batch-copy-memory.php
 */

error_reporting(E_ALL);
ini_set('memory_limit', '64M');

$source = file_get_contents(dirname(__DIR__) . '/admin/models/items.php');
$method = static function ($name) use ($source)
{
	$start = strpos($source, 'private function ' . $name . '(');
	if ($start === false) throw new RuntimeException($name . '() not found');
	$code = ''; $depth = 0; $opened = false;
	foreach (token_get_all('<?php ' . substr($source, $start)) as $token)
	{
		if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
		$code .= is_array($token) ? $token[1] : $token;
		if ($token === '{') { $depth++; $opened = true; }
		if ($token === '}' && --$depth === 0 && $opened) break;
	}
	return $code;
};

/** Stands in for the translator: marks the value it was asked for */
class FlexicontentItemTranslator
{
	public static function fieldValue($translation, $field) { return 'T:' . $field->value; }
	public static function versionValue($translation, $cv, $row, $core_ids) { return 'T:' . $cv->value; }
}

/** Records the statements instead of sending them */
class CopyRowsDb
{
	public $count = 0, $largest = 0, $hash = '', $last = '';
	public function Quote($value) { return "'" . addslashes($value) . "'"; }
	public function setQuery($sql)
	{
		$this->count++;
		$this->largest = max($this->largest, strlen($sql));
		$this->hash = hash('sha256', $this->hash . $sql);
		$this->last = strlen($sql) < 4096 ? $sql : '';
		return $this;
	}
	public function execute() {}
}

eval('class CopyRows {
	public $_db;
	public function fields($sql, $fields, $newId, $translation) { $this->insertCopyRows($sql, $this->copyFieldTuples($fields, $newId, $translation)); }
	public function versions($sql, $rows, $newId, $cats, $translation) { $this->insertCopyRows($sql, $this->copyVersionTuples($rows, $newId, $cats, $translation, new stdClass, array())); }
	public function tuples($rows) { return $this->copyVersionTuples($rows, 2, array(), null, new stdClass, array()); }
	' . $method('copyFieldTuples') . $method('copyVersionTuples') . $method('insertCopyRows') . '
}');

$fail = static function ($label) { throw new RuntimeException($label); };
$copy = new CopyRows;

// 1. The rows come from generators: nothing is quoted before the first statement is built
if (!$copy->tuples(array()) instanceof Generator) $fail('The version rows are not a generator');

$model = substr($source, strpos($source, 'function copyitems('), strpos($source, 'function moveitem(') - strpos($source, 'function copyitems('));
foreach (array('copyFieldTuples(', 'copyVersionTuples(') as $call)
{
	if (strpos($model, '$this->insertCopyRows(') === false || strpos($model, '$this->' . $call) === false) $fail('copyitems() does not use ' . $call);
}

// 2. Small rows: same statements as a plain loop would build, in order, 100 rows at most per statement
$rows = array();
for ($i = 1; $i <= 250; $i++) $rows[] = (object) array('field_id' => 70, 'valueorder' => $i, 'suborder' => 1, 'value' => "it's " . $i);
$rows[] = (object) array('field_id' => 13, 'valueorder' => 1, 'suborder' => 1, 'value' => 'old categories');
$rows[] = (object) array('field_id' => 71, 'valueorder' => 1, 'suborder' => 1, 'value' => '');

$copy->_db = new CopyRowsDb;
$copy->versions('V ', $rows, 9, array(4, 5), null);
if ($copy->_db->count !== 3) $fail('252 small version rows: ' . $copy->_db->count . ' statements');
$expected = "V (1,70,9,201,1,'it\\'s 201')";
if (strpos($copy->_db->last, $expected) !== 0) $fail('Order or quoting of the version rows changed');
if (strpos($copy->_db->last, "(1,13,9,1,1,'" . addslashes(serialize(array(4, 5))) . "'),(1,71,9,1,1,'')") === false) $fail('Version 1 does not carry the categories of the copy');

// Field values: empty values are skipped, a translation replaces the value
$copy->_db = new CopyRowsDb;
$fresh = array();
foreach (array(array(70, 249, "it's 249"), array(70, 250, "it's 250"), array(13, 1, 'old categories'), array(71, 1, '')) as $r)
{
	$fresh[] = (object) array('field_id' => $r[0], 'valueorder' => $r[1], 'suborder' => 1, 'value' => $r[2]);
}
$copy->fields('F ', $fresh, 9, null);
if ($copy->_db->last !== "F (70,9,249,1,'it\\'s 249'),(70,9,250,1,'it\\'s 250'),(13,9,1,1,'old categories')") $fail('Field rows: ' . $copy->_db->last);
$copy->_db = new CopyRowsDb;
$copy->fields('F ', array((object) array('field_id' => 70, 'valueorder' => 1, 'suborder' => 1, 'value' => 'a')), 9, array('x'));
if ($copy->_db->last !== "F (70,9,1,1,'T:a')") $fail('Translated field row: ' . $copy->_db->last);
unset($rows);

// 3. One article version with 144 values of about 256 KiB: fits in 64 MiB, two rows per statement
$rows = array();
for ($i = 1; $i <= 144; $i++) $rows[] = (object) array('field_id' => 70, 'valueorder' => $i, 'suborder' => 1, 'value' => str_repeat('v', 262000) . $i);
$before = memory_get_usage();
$copy->_db = new CopyRowsDb;
$copy->versions('V ', $rows, 9, array(4), null);
$extra = memory_get_peak_usage() - $before;

if ($copy->_db->count !== 72) $fail('144 large rows: ' . $copy->_db->count . ' statements');
if ($copy->_db->largest > 600000) $fail('A statement of ' . $copy->_db->largest . ' bytes');
// Room for a few rows and one statement, not for all 144 quoted rows (about 36 MiB)
if ($extra > 8 * 1048576) $fail('The copy needed ' . round($extra / 1048576, 1) . ' MiB on top of the loaded rows');

echo 'Batch copy rows are sent as they are built: ' . $copy->_db->count . ' statements, '
	. round($extra / 1048576, 1) . " MiB above the loaded rows\n";
