<?php
/** Run the type resolution from the actual form and plugin with a fixed published type list. */
class ArrayHelper {
    public static function toInteger($list) { return array_map('intval', $list); }
}
$root = dirname(__DIR__);
$db = file_get_contents($root . '/site/classes/helpers/db.php');
$start = strpos($db, 'public static function searchTypes(');
$method = $start === false ? '' : substr($db, $start, strpos($db, "\n\t}", $start) + 3 - $start);
eval('class flexicontent_db {
    public static function getTypeData(...$args) {
        return [1 => (object) ["id" => 1], 2 => (object) ["id" => 2], 3 => (object) ["id" => 3]];
    }
    ' . $method . '}');

class SearchForm {
    public $searchTypeScope, $scope, $choice;
    public function get($key, ...$args) { return $key === 'searchtypes' ? $this->scope : $this->choice; }
    public function resolve($code, $scope, $choice) {
        $this->scope = $scope;
        $this->choice = $choice;
        $jinput = $this;
        $canseltypes = $type_based_search = true;
        $contenttypes = [1, 2, 3];
        return eval($code . 'return [array_values($contenttypes), $single_contenttype];');
    }
}
$form = new SearchForm;
foreach (['site/views/search/view.html.php', 'plugins/search/flexiadvsearch/flexiadvsearch.php'] as $file) {
    $src = file_get_contents($root . '/' . $file);
    $start = strpos($src, '// Type data and configuration');
    $end = strpos($src, 'Text Search Fields of the search form', $start);
    $code = substr($src, $start, strrpos(substr($src, 0, $end), '/**') - $start);
    foreach ([
        [[], [], [1, 2, 3], false],
        [[2], [], [2], 2],
        [[2, 3], [''], [2, 3], false],
        [[2, 3], [3], [3], 3],
        [[2, 3], [1, 2], [2], 2],
        [[], [3, 2, 3], [2, 3], false],
        [[1, 7], [], [1], 1],
        [[7], [], [], false],
    ] as [$scope, $choice, $expected, $single]) {
        $result = $form->resolve($code, $scope, $choice);
        if (($result ?: [[], false]) !== [$expected, $single]) {
            throw new RuntimeException($file . ' wrong types ' . json_encode([$scope, $choice, $result]));
        }
    }
}
