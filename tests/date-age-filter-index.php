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

// The date pickers show and post the day in the label format: the search view turns it into the day that the index holds
class DatabaseInterface {}
class CalendarDb { public function quote($text) { return "'" . addslashes($text) . "'"; } }
class CalendarContainer { public function get($name) { return new CalendarDb; } }
eval('namespace Joomla\CMS; class Factory { public static function getContainer() { return new \CalendarContainer; } }');
$start = strpos($source, 'static function searchCalendarValueFormat(');
$end = strpos($source, 'static function getFilterValuesSearch(', $start);
if ($start === false || $end === false) throw new RuntimeException('Missing calendar value method');
eval('class FlexicontentCalendar { ' . substr($source, $start, $end - $start) . ' }');
$format = static fn($type, array $params) => FlexicontentCalendar::searchCalendarValueFormat((object) array('field_type' => $type, 'parameters' => new Registry($params)));
$want = "COALESCE(DATE_FORMAT(STR_TO_DATE(__filtervalue__, '%d/%m/%Y'), '%Y-%m-%d'), __filtervalue__)";
foreach (array('date', 'created', 'modified') as $type)
{
	foreach (array(1, 3) as $picker)
	{
		foreach (array(0, 1) as $age)
		{
			if (!$same($format($type, array('display_filter_as_s' => $picker, 'filter_as_age_s' => $age, 'date_filter_label_format_s' => '%d/%m/%Y')), $want)) throw new RuntimeException("Day-first calendar of $type, mode $picker, age $age");
		}
		if ($format($type, array('display_filter_as_s' => $picker)) !== null || $format($type, array('display_filter_as_s' => $picker, 'date_filter_label_format_s' => '%Y-%m-%d')) !== null) throw new RuntimeException('The default format needs no conversion');
		if ($format($type, array('display_filter_as_s' => $picker, 'date_filter_label_format' => '%d/%m/%Y')) !== null) throw new RuntimeException('Only the search view format counts');
	}
	if ($format($type, array('display_filter_as_s' => 0, 'date_filter_label_format_s' => '%d/%m/%Y')) !== null) throw new RuntimeException('Lists of values post the stored value');
}
if ($format('text', array('display_filter_as_s' => 1, 'date_filter_label_format_s' => '%d/%m/%Y')) !== null) throw new RuntimeException('Only date fields have a calendar');
if (strpos($format('date', array('display_filter_as_s' => 3, 'date_filter_label_format_s' => "%d' OR 1=1 -- ")), "'%d\\' OR 1=1 --'") === false) throw new RuntimeException('The format must be quoted');
if (strpos($source, 'if (!isset($filter->filter_valueformat) && ($calendar_format = self::searchCalendarValueFormat($filter)))') === false) throw new RuntimeException('The search view does not convert the picked day');
// The indexer stores the day for the pickers, as a save of the item does
if (strpos(substr($date, strpos($date, 'private function _prepareForSearchIndexing(')), '!in_array($display_filter_as, array(1, 3)) ? $date_valformat : $date_txtformat') !== false) throw new RuntimeException('The indexer must store the day, not the label text');
echo "Date age filter index passed\n";
