<?php
namespace Joomla\CMS\Router {
    class Route { public static function _($url, $html = true) { return $url; } }
}
namespace {
    class Factory {
        public static function getApplication() { return (object) ['input' => new self]; }
        public function __get($key) { return $this; }
        public function get($key, $default = null) { return $this->getInt($key, $default); }
        public function getInt($key, $default = 0) { return $this->getArray()[$key] ?? $default; }
        public function getArray() {
            return ['filter_8' => ['tea & coffee', 'a+b'], 'orderby' => 'title',
                'limitstart' => 20, 'limit' => 10, 'task' => 'ignore'];
        }
    }
    $src = file_get_contents(dirname(__DIR__) . '/site/classes/helpers/html.php');
    $start = strpos($src, 'static function getCatViewFilterVars(');
    $end = strpos($src, "\n\t}", $start);
    eval('class flexicontent_html {
        static function createCatLink($slug, &$url) { $url = "index.php?cid=3"; }
        ' . substr($src, $start, $end - $start) . '}}');
    $view = 'category';
    $base = $slug = '';
    $start = strpos($src, '$memory_limit = ini_get(');
    $end = strpos($src, 'elseif ($view == FLEXI_ITEMVIEW)', $start);
    ini_set('memory_limit', '-1');
    eval(substr($src, $start, $end - $start));
    foreach ([[$link, 20, 10], [$link_all_pages, 0, 20000]] as [$url, $offset, $size]) {
        parse_str(parse_url(html_entity_decode($url), PHP_URL_QUERY), $query);
        if (($query['filter_8'] ?? []) !== ['tea & coffee', 'a+b'] || $query['orderby'] !== 'title'
            || (int) $query['start'] !== $offset || (int) $query['limit'] !== $size || isset($query['task'])) {
            throw new RuntimeException("CSV query mismatch in $url");
        }
    }
}
