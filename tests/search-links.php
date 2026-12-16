<?php
namespace Joomla\CMS\Router {
    class Route { public static function _($url) { return $url; } }
}
namespace Joomla\Component\Content\Site\Helper {
    class RouteHelper { public static function getArticleRoute($id) { return 'article/' . $id; } }
}
namespace {
    define('FLEXI_J40GE', true);
    class FlexicontentHelperRoute {
        public static function getItemRoute($id) { return 'item/' . $id; }
    }
    $typeData = [7 => (object) ['params' => new class {
        public function get($key, $fallback) { return 1; }
    }]];
    foreach (['flexisearch', 'flexiadvsearch'] as $plugin) {
        $source = file_get_contents(dirname(__DIR__) . "/plugins/search/$plugin/$plugin.php");
        $at = strpos($source, "'allow_jview'");
        $start = strrpos(substr($source, 0, $at), 'if(');
        $end = strpos($source, '}', strpos($source, 'FlexicontentHelperRoute::getItemRoute', $at));
        foreach ([1 => 'article', 2 => 'article', -5 => 'item', 0 => 'item'] as $state => $view) {
            $item = (object) ['type_id' => 7, 'state' => $state, 'slug' => '8:title',
                'catslug' => '3:cat', 'categoryslug' => '3:cat', 'language' => '*'];
            eval(substr($source, $start, $end - $start + 1));
            if ($item->href !== "$view/8:title") throw new RuntimeException("$plugin routed state $state to $item->href");
        }
        if (!str_contains($source, 'i.title AS title, i.state,')) throw new RuntimeException("Missing state in $plugin");
    }
}
