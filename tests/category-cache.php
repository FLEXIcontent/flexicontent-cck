<?php
namespace Joomla\CMS {
    class Factory {
        public static $cleaned = [];
        public static function getContainer() { return new self; }
        public function get($key) { return $this; }
        public function createCacheController(...$args) { return $this; }
        public function clean($group) { self::$cleaned[] = $group; }
    }
}
namespace {
    define('FLEXI_CACHE', true);
    class plgSystemFlexisystem {
        public static function getCategoriesTree() { return [2 => (object) [], 3 => (object) []]; }
    }
    $src = file_get_contents(dirname(__DIR__) . '/site/classes/flexicontent.categories.php');
    $start = strpos($src, 'global $globalcats;', strpos($src, 'function buildcatselect('));
    $code = substr($src, $start, strpos($src, '$cparams =', $start) - $start);
    $globalcats = [1 => (object) []];
    $list = [(object) ['id' => 2], (object) ['id' => 3]];
    eval($code);
    eval($code);
    if (!isset($globalcats[2], $globalcats[3]) || Joomla\CMS\Factory::$cleaned !== ['com_flexicontent_cats', 'com_flexicontent_tree']) {
        throw new RuntimeException('Refresh the stale tree once and reuse it for the second selector');
    }
}
