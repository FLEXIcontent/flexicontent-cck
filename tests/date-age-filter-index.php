<?php
/** A date filter shown as age in the search view: the index keeps the day, the age is calculated when the filter is used. */
class Registry
{
	public function __construct(private array $data = array()) {}
	public function get($key, $default = null) { return $this->data[$key] ?? $default; }
}
$source = file_get_contents(__DIR__ . '/../site/classes/flexicontent.fields.php');
$start = strpos($source, 'static function indexedDateAgeColumn(');
$end = strpos($source, 'static function getFilterValuesSearch(', $start);
if ($start === false || $end === false) throw new RuntimeException('Missing age column method');
eval('class FlexicontentFields { ' . substr($source, $start, $end - $start) . ' }');

$column = static fn($type, array $params, $tbl = 'fs') => FlexicontentFields::indexedDateAgeColumn((object) array('field_type' => $type, 'parameters' => new Registry($params)), $tbl);
$same = static fn($got, $want) => $got !== null && trim($got) === $want;
if ($column('date', array()) !== null || $column('date', array('filter_as_age' => 1)) !== null) throw new RuntimeException('Only the search view option counts');
if ($column('text', array('filter_as_age_s' => 1)) !== null) throw new RuntimeException('Only date fields have an age');
if (!$same($column('date', array('filter_as_age_s' => 1)), 'TIMESTAMPDIFF(MONTH, fs.value_id, CURDATE())')) throw new RuntimeException('Month is the default group');
if (!$same($column('date', array('filter_as_age_s' => 1, 'date_filter_group_s' => 'year'), 'ai'), 'TIMESTAMPDIFF(YEAR, ai.value_id, CURDATE())')) throw new RuntimeException('Year group');
if (!$same($column('created', array('filter_as_age_s' => 1, 'date_filter_group_s' => 'day')), 'TIMESTAMPDIFF(DAY, fs.value_id, CURDATE())')) throw new RuntimeException('Day group');
// The date pickers post calendar dates: no age column, the stored day itself is compared
foreach (array(1, 3) as $picker)
{
	if ($column('date', array('filter_as_age_s' => 1, 'date_filter_group_s' => 'year', 'display_filter_as_s' => $picker)) !== null) throw new RuntimeException('A date picker compares dates, not ages');
}
if (!$same($column('text', array('filter_as_age_s' => 1, 'isdate' => 1, 'date_filter_group_s' => 'x; DROP')), 'TIMESTAMPDIFF(DAY, fs.value_id, CURDATE())')) throw new RuntimeException('Unknown group');

// Both readers of the index use the column, and nothing stores an age any more
foreach (array("\$colname = self::indexedDateAgeColumn(\$filter, 'fs') ?: \$colname;", "if (\$agecol = self::indexedDateAgeColumn(\$filter, 'ai'))", "' AND ' . \$agecol . ' IS NOT NULL'") as $use)
{
	if (strpos($source, $use) === false) throw new RuntimeException('The search view does not use the age column: ' . $use);
}
$date = file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/date/date.php');
$start = strpos($date, 'private function _prepareForSearchIndexing(');
if ($start === false || stripos(substr($date, $start), 'TIMESTAMPDIFF') !== false) throw new RuntimeException('The date field still stores an age in the index');
$start = strpos($source, "case 'created': case 'modified':");
$end = strpos($source, 'break;', $start);
if ($start === false || stripos(substr($source, $start, $end - $start), "TIMESTAMPDIFF('") !== false || strpos(substr($source, $start, $end - $start), 'TIMESTAMPDIFF(\' . $filter_age_type') !== false)
{
	throw new RuntimeException('Created / modified still store an age in the index');
}
// The list of ages changes at midnight: it is not taken from the filter cache
if (strpos($source, "elseif (FLEXI_CACHE && !(\$isSearchView && self::indexedDateAgeColumn(\$filter, 'ai')))") === false) throw new RuntimeException('The ages of the search view must not come from the filter cache');
// A save of an item stores the day for created / modified too, as the indexer does
$core = file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/core/core.php');
if (strpos($core, "if (\$field->parameters->get('filter_as_age' . \$_s, 0))") === false) throw new RuntimeException('The save of created / modified must store the day for an age filter');
echo "Date age filter index passed\n";
