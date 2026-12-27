<?php
class ArrayHelper { public static function toInteger($values) { return array_map('intval', $values); } }
$src = file_get_contents(dirname(__DIR__) . '/admin/views/item/view.html.php');
$start = strpos($src, '$request_maincat =');
$end = strpos($src, '$item->cats = $item->categories;', $start);
$code = substr($src, $start, $end - $start);
$option = 'com_flexicontent';
$app = $page_params = $jinput = new class {
    public $filter, $catid, $parent = 0, $parentDisabled = 1;
    public function isClient($client) { return $client === 'administrator'; }
    public function getUserState($key, $default) { return $key === 'com_flexicontent.items_default.filter_cats' ? $this->filter : $default; }
    public function getUserStateFromRequest(...$args) { return 0; }
    public function get($key, $default = null, $type = '') {
        return ['catid' => $this->catid, 'catid_default' => 8, 'catid_allowed_parent' => $this->parent,
            'catid_allowed_parent_disable' => $this->parentDisabled][$key] ?? $default;
    }
};
// The user can create items in every category except 6. Category 4 is below 3, 9 is not
$user = new class { public function authorise($action, $asset) { return $action !== 'core.create' || $asset !== 'com_content.category.6'; } };
$globalcats = [3 => (object) ['ancestorsarray' => [3]], 4 => (object) ['ancestorsarray' => [3, 4]], 9 => (object) ['ancestorsarray' => [9]]];
foreach ([
    // filter, category of the request, may change the main category, allowed parent, parent itself not selectable, expected
    [4, 0, true, 0, 1, 4], [[4, 7], 0, true, 0, 1, 4], [4, 9, true, 0, 1, 9], [0, 0, true, 0, 1, 8],
    // Locked: the save uses the default category of the type
    [4, 0, false, 0, 1, 8], [4, 9, false, 0, 1, 8], [0, 0, false, 0, 1, 8],
    // A filter on a category that the form does not offer
    [6, 0, true, 0, 1, 8], [4, 0, true, 3, 1, 4], [9, 0, true, 3, 1, 8], [3, 0, true, 3, 1, 8], [3, 0, true, 3, 0, 3],
] as $case) {
    [$filter, $explicit, $change, $app->parent, $app->parentDisabled, $expected] = $case;
    $item = (object) ['catid' => 0];
    $perms = ['canchange_cat' => $change];
    $app->filter = $filter;
    $app->catid = $explicit;
    eval($code);
    if ($item->catid !== $expected || array_diff($item->categories, [$expected])) {
        throw new RuntimeException('Unexpected category assignment for ' . json_encode($case) . ': ' . json_encode($item));
    }
}
echo "Main category of a new item passed\n";
