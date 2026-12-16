<?php
class ArrayHelper { public static function toInteger($values) { return array_map('intval', $values); } }
$src = file_get_contents(dirname(__DIR__) . '/admin/views/item/view.html.php');
$start = strpos($src, '$request_maincat =');
$end = strpos($src, '$item->cats = $item->categories;', $start);
$code = substr($src, $start, $end - $start);
$option = 'com_flexicontent';
$app = $page_params = $jinput = new class {
    public $filter, $catid;
    public function isClient($client) { return $client === 'administrator'; }
    public function getUserState($key, $default) { return $key === 'com_flexicontent.items_default.filter_cats' ? $this->filter : $default; }
    public function getUserStateFromRequest(...$args) { return 0; }
    public function get($key, $default = null, $type = '') {
        return ['catid' => $this->catid, 'catid_default' => 8][$key] ?? $default;
    }
};
foreach ([[4, 0, 4], [[4, 7], 0, 4], [4, 9, 9], [0, 0, 8]] as [$filter, $explicit, $expected]) {
    $item = (object) ['catid' => 0];
    $app->filter = $filter;
    $app->catid = $explicit;
    eval($code);
    if ($item->catid !== $expected || array_diff($item->categories, [$expected])) {
        throw new RuntimeException('Unexpected category assignment for ' . json_encode([$filter, $explicit]));
    }
}
