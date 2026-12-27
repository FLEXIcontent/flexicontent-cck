<?php
// The numbers next to the filter values of a category list follow the chosen letter of the alphabetical index.
class FlexicontentFields {
    public static $calls = [];
    static function createFilterValues($filter, $join, $where, $filters) {
        self::$calls[] = [$join, $where, $filters];
        return ['active'];
    }
}
class CountCase {
    function run($code, $catview, $requireAll = 0) {
        global $fc_catview;
        $fc_catview = $catview;
        $filter = (object) ['id' => 7];
        [$isCategoryView, $isSearchView, $faceted_filter, $require_all_values] = [true, false, 2, $requireAll];
        $indexed_elements = $lang_code = false;
        $search_prop = '';
        $faceted_overlimit_msg = 1;
        $results_page = ['page'];
        FlexicontentFields::$calls = [];
        eval($code);
        return [$results_active, $view_where];
    }
}
$source = file_get_contents(dirname(__DIR__) . '/site/classes/flexicontent.fields.php');
$section = function ($from, $to) use ($source) {
    $start = strpos($source, $from, strpos($source, 'static function createFilter(&'));
    $end = strpos($source, $to, $start);
    if (!$start || !$end) throw new RuntimeException("Missing: $from");
    return substr($source, $start, $end - $start);
};
$code = $section("\$view_join = '';", '// Search view, use parameter to decide')
    . $section('$faceted_max_item_limit = ', '// Decide which results to show');
$view = ['join_clauses' => ' J', 'join_clauses_with_text' => ' JT', 'where_conf_only' => ' WHERE 1', 'search' => '', 'view_total' => 5, 'filters_where' => [], 'alpha_where' => ''];
$letter = ' AND i.title REGEXP "^(a)"';
$cases = [
    // changed parts of the view, "require all values", numbers from the page or [condition, filters]
    'nothing chosen' => [[], 0, null],
    'letter' => [['alpha_where' => $letter], 0, [' WHERE 1' . $letter, []]],
    'only this filter' => [['filters_where' => [7 => ' F7']], 0, null],
    'this filter and a letter' => [['filters_where' => [7 => ' F7'], 'alpha_where' => $letter], 0, [' WHERE 1' . $letter, [7 => ' F7']]],
    'this filter, all values required' => [['filters_where' => [7 => ' F7']], 1, [' WHERE 1', [7 => ' F7']]],
    'another filter and a letter' => [['filters_where' => [8 => ' F8'], 'alpha_where' => $letter], 0, [' WHERE 1' . $letter, [8 => ' F8']]],
    'text and a letter' => [['search' => ' T', 'alpha_where' => $letter], 0, [' WHERE 1' . $letter, []]],
    'text' => [['search' => ' T'], 0, [' WHERE 1', []]],
];
foreach ($cases as $name => [$change, $requireAll, $expected]) {
    [$active, $where] = (new CountCase)->run($code, $change + $view, $requireAll);
    $calls = FlexicontentFields::$calls;
    if ($where !== ' WHERE 1') throw new RuntimeException("$name: the letter is in the cached numbers of the page");
    if ($expected === null ? $calls || $active !== ['page'] : count($calls) !== 1 || $active !== ['active'] || $calls[0] !== [' JT', $expected[0], $expected[1]]) {
        throw new RuntimeException("$name: wrong numbers " . json_encode($calls));
    }
}
echo "Filter numbers with a letter passed\n";
