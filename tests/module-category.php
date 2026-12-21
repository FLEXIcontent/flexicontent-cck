<?php
$src = file_get_contents(dirname(__DIR__) . '/modules/mod_flexicontent/helper.php');
$start = strpos($src, '$linkCats = array();');
$user = new class { public function getAuthorisedViewLevels() { return [1]; } };
$params = new class { public function get($key) { return 0; } };
$behaviour_cat = $link_via_main = false;
$method_cat = 3;
$catids_arr = [10, 11, 12];
foreach ($catids_arr as $id) {
    $globalcats[$id] = (object) ['slug' => "$id:cat", 'published' => 1, 'access' => $id === 10 ? 2 : 1];
}
if ($start !== false) {
    eval(substr($src, $start, strpos($src, '$items_query_data', $start) - $start));
}
foreach ([12 => '12:cat', 0 => '11:cat'] as $catid => $expected) {
    $_id = 4;
    $_rows = [4 => (object) ['catid' => 2, 'categoryslug' => '2:main', 'itemcats' => '2,10,11,12']];
    $rows = [];
    $loop = strpos($src, 'foreach ($content as $_id)', strpos($src, 'GROUP_CONCAT(rel.catid SEPARATOR'));
    $end = strpos($src, "\n\t\t\t}", $loop);
    $content = [4];
    $idsByCategory = [12 => [4], 0 => [4]];
    eval(substr($src, $loop, $end + 5 - $loop));
    if ($_rows[4]->categoryslug !== '2:main') throw new RuntimeException('Shared item modified');
    if ($rows[0]->categoryslug !== $expected) throw new RuntimeException("Expected eligible category $expected");
}
