<?php
// Items module: "Exclude categories" leaves out the chosen categories and their subcategories
$src = file_get_contents(dirname(__DIR__) . '/modules/mod_flexicontent/helper.php');
if (!preg_match('/private static function withoutCategories.*?\n\t}/s', $src, $m)) throw new RuntimeException('withoutCategories() not found');
eval('class ExcludeCategoriesProbe {' . str_replace('private', 'public', $m[0]) . '}');

$globalcats = [
    10 => (object) ['descendantsarray' => [10, 11, 12, 13]],
    12 => (object) ['descendantsarray' => [12, 13]],
];

foreach ([
    'subcategories go too'     => [['11', '12', '13'], [12], ['11']],
    'nothing to exclude'       => [['11', '12'], [], ['11', '12']],
    'unknown category'         => [['11', '12'], [99], ['11', '12']],
    'everything is left out'   => [['11', '12'], [10], []],
] as $case => [$catids, $excluded, $expected]) {
    if (ExcludeCategoriesProbe::withoutCategories($catids, $excluded) !== $expected) throw new RuntimeException("Failed: $case");
}
