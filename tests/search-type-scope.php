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

// Submit the plain form and then search again from the results page.
// A type excluded by the module must stay excluded on both requests.
define('FLEXI_NO_SITE_ASSETS', true);
class Text {
    public static function _($key) { return $key; }
}
class PlainSearch {
    public $action = '/search', $searchword = 'catalog', $searchTypeScope;
    public function __construct(public array $types) {}
    public function get($name, ...$args) { return $this->types; }
    public function getString($name, $fallback) { return $this->searchword; }
    public function submit($file, $start) {
        $src = file_get_contents(dirname(__DIR__) . '/' . $file);
        $offset = strpos($src, $start);
        $params = $this;
        $app = (object) ['input' => $this];
        $action = $this->action;
        ob_start();
        eval(substr($src, $offset, strpos($src, '$txtmode =', $offset) - $offset));
        $html = ob_get_clean();
        if (!str_contains($html, 'name="q"') || str_contains($html, '<script')) {
            throw new RuntimeException("Expected a plain search form in $file");
        }
        preg_match_all('/name="searchtypes\[\]"\s+value="(\d+)"/', $html, $matches);
        return array_map('intval', $matches[1]);
    }
}
foreach ([[[2], [2]], [[2, 7, 3, 2], [2, 3]], [[7], []], [[], []]] as [$types, $expected]) {
    $plain = new PlainSearch($types);
    $scope = $plain->submit('modules/mod_flexiadvsearch/tmpl/default.php', '$contenttypes = $params->get(');
    [, , , $plain->searchTypeScope] = flexicontent_db::searchTypes(flexicontent_db::getTypeData(), $scope, []);
    $again = $plain->submit('site/views/search/tmpl/default_form.php', "if (defined('FLEXI_NO_SITE_ASSETS'))");
    if ($scope !== $expected || $again !== $expected) {
        throw new RuntimeException('Plain search lost its types ' . json_encode([$types, $scope, $again]));
    }
}
