<?php
namespace Joomla\CMS {
    class Factory {
        public static $app;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return self::$app; }
    }
}
namespace Joomla\CMS\Language {
    class Associations {
        public static function getAssociations(...$args) { return ['fr-FR' => (object) ['id' => 23]]; }
    }
    class LanguageHelper {
        public static function getLanguages($key) { return ['fr-FR' => (object) ['sef' => 'fr']]; }
    }
}
namespace Joomla\Component\Categories\Administrator\Helper {
    class CategoryAssociationHelper {}
}
namespace {
    define('_JEXEC', true);
    define('FLEXI_J40GE', true);
    define('FLEXI_FALANG', false);
    class FlexicontentHelperRoute {
        public static function getCategoryRoute($cid, $menu, $vars, $record) {
            return 'index.php?Itemid=' . $menu . '&' . http_build_query($vars);
        }
    }
    // Exercise the real dispatch. Replace the legacy category fallback with an empty menu result.
    $source = file_get_contents(dirname(__DIR__) . '/site/helpers/association.php');
    $source = substr($source, 0, strpos($source, 'private static function _getMenuAssociations'));
    eval('?>' . $source . 'private static function _getMenuAssociations($view, $id) { return []; }}');
    $app = Joomla\CMS\Factory::$app = new class {
        public $input, $query, $layout;
        public function get($key, ...$args) { return null; }
        public function getInt($key) { return $key === 'cid' ? 0 : 17; }
        public function getString($key, $default) { return '17:example'; }
        public function getCmd($key) { return $this->layout; }
        public function getMenu() { return $this; }
        public function getActive() { return (object) ['id' => 4, 'language' => 'en-GB']; }
        public function getItem($id) { return (object) ['id' => $id, 'query' => $this->query]; }
    };
    $app->input = $app;
    foreach (['author' => 'authorid', 'tags' => 'tagid'] as $layout => $key) {
        $app->layout = $layout;
        $app->query = ['option' => 'com_flexicontent', 'layout' => $layout];
        $links = FlexicontentHelperAssociation::getAssociations(0, 'category');
        parse_str(parse_url($links['fr-FR'] ?? '', PHP_URL_QUERY) ?? '', $vars);
        if ($vars !== ['Itemid' => '23', 'layout' => $layout, $key => '17:example', 'lang' => 'fr']) {
            throw new RuntimeException("Lost $layout context");
        }
        $app->query[$key] = 91;
        if (FlexicontentHelperAssociation::getAssociations(0, 'category')) throw new RuntimeException('Wrong menu');
    }
}
