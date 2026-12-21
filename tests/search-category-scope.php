<?php
/** Check how display() distinguishes explicit search categories from routing defaults. */
$src = file_get_contents(dirname(__DIR__) . '/site/views/search/view.html.php');
$part = static function ($from, $to) use ($src) {
    $start = strpos($src, $from);
    $end = strpos($src, $to, $start);
    if ($start === false || $end === false) throw new RuntimeException('Missing search view block');
    return substr($src, $start, $end - $start);
};
$scope = $part('$hasExplicitCategory =', "// Get view's Model");
$links = $part('if ($hasExplicitCategory)', '$_sh404sef =');

class SearchInput {
    public $get, $post;
    public function __construct(public array $values) {}
    public function exists($key) { return array_key_exists($key, $this->values); }
    public function getInt($key) { return (int) ($this->values[$key] ?? 0); }
    public function set($key, $value) { $this->values[$key] = $value; }
    public function getArray() { return $this->values; }
}

foreach ([
    ['category', [], [], 0, null],
    ['category', ['cid'=>'10'], [], 10, 10],
    ['category', [], ['cid'=>'10'], 10, 10],
    ['category', ['cid'=>'12'], [], 12, 12],
    ['category', ['cid'=>'0'], [], 0, 0],
    ['search', [], [], 10, null],
    ['search', ['cid'=>'0'], [], 0, 0],
] as [$view, $get, $post, $expected, $link]) {
    $menu = (object) ['query'=>['option'=>'com_flexicontent', 'view'=>$view, 'cid'=>'10']];
    $get += ['option'=>'com_flexicontent', 'q'=>'orchid', 'start'=>'5'];
    $jinput = new SearchInput($post + $get + $menu->query);
    $jinput->get = new SearchInput($get);
    $jinput->get->get = $jinput->get;
    $jinput->post = new SearchInput($post);
    $pageNav = new class {
        public $params = [];
        public function setAdditionalUrlParam($key, $value) { $this->params[$key] = $value; }
    };
    eval($scope);
    eval($links);
    if ($jinput->getInt('cid') !== $expected || ($pageNav->params['cid'] ?? null) !== $link
        || $pageNav->params['q'] !== 'orchid' || isset($pageNav->params['option']) || isset($pageNav->params['start'])) {
        throw new RuntimeException('Search category or pagination parameters changed');
    }
}
echo "Explicit category filters and menu defaults passed\n";
