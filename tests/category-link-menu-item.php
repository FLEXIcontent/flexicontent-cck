<?php
// Links of categories and items without an own menu item: the current or default menu item is used only when the link works under it.
namespace Joomla\CMS {
    class Factory {
        public static $active;
        // id => query of the menu item
        const MENUS = [
            1 => ['view' => 'flexicontent'], 2 => ['view' => 'category', 'cid' => 5], 3 => ['view' => 'category', 'layout' => 'author', 'authorid' => 9],
            4 => ['view' => 'category', 'layout' => 'mcats', 'cids' => '5,6'], 5 => ['view' => 'item', 'id' => 3], 6 => ['view' => 'category', 'cid' => 0],
        ];
        public static function getApplication() { return new self; }
        public function isClient($client) { return $client === 'site'; }
        public function getLanguage() { return $this; }
        public function getTag() { return 'en-GB'; }
        public function getMenu(...$args) { return $this; }
        public function getActive() { return $this->getItem(self::$active); }
        public function getItem($id) {
            $query = self::MENUS[(int) $id] ?? null;
            return $query ? (object) ['id' => (int) $id, 'query' => ['option' => 'com_flexicontent'] + $query, 'language' => '*'] : null;
        }
    }
}
namespace Joomla\CMS\Component {
    class ComponentHelper {
        public static $params;
        public static function getParams($key) { return new self; }
        public function get($key, $default = null) { return self::$params[$key] ?? $default; }
    }
}
namespace Joomla\CMS\Language {
    class Multilanguage { public static function isEnabled() { return false; } }
}
namespace {
    use Joomla\CMS\Component\ComponentHelper;
    use Joomla\CMS\Factory;

    define('FLEXI_ITEMVIEW', 'item');
    class plgSystemFlexisystem { static function getCategoriesTree() {} }
    $globalcats = [7 => (object) ['language' => '*', 'ancestorsarray' => [7]]];
    $source = file_get_contents(dirname(__DIR__) . '/site/helpers/route.php');
    $source = substr($source, strpos($source, 'class FlexicontentHelperRoute'));
    // The lookup of menu items finds none for the category, its parents and the item
    $source = preg_replace('~(static function _find(?:Category|Item)\([^)]*\)\s*\{)~', '$1 return null;', $source, -1, $count);
    if ($count !== 2) throw new RuntimeException('Menu item lookup missing');

    $cases = [
        // current menu item (or none: only the configured one is used), configured item, URLs without IDs, menu item of a category link, of an item link
        ['directory', 1, 0, 0, 1, 1], ['directory, no IDs', 1, 0, 1, 1, 1],
        ['other category', 2, 1, 0, 2, 2], ['other category, no IDs', 2, 1, 1, 1, 1],
        ['author', 3, 1, 0, 1, 3], ['author, no IDs', 3, 1, 1, 1, 1],
        ['categories list', 4, 1, 0, 1, 4], ['categories list, no IDs', 4, 1, 1, 1, 1],
        ['item', 5, 1, 0, 5, 5], ['item, no IDs', 5, 1, 1, 5, 5],
        ['category without id, no IDs', 6, 1, 1, 6, 6],
        ['both do not fit', 3, 4, 1, 0, 0],
        ['configured author', null, 3, 0, 0, 3], ['configured author, no IDs', null, 3, 1, 0, 0],
        ['configured directory', null, 1, 1, 1, 1], ['nothing configured', null, 0, 0, 0, 0],
    ];
    foreach ($cases as $n => [$name, $active, $configured, $noIds, $category, $item]) {
        // A class of its own for each case, because the methods remember their results
        $class = 'FlexicontentHelperRoute' . $n;
        eval(str_replace('FlexicontentHelperRoute', $class, $source));
        Factory::$active = $active;
        ComponentHelper::$params = ['default_menuitem_preference' => $active ? 1 : 2, 'default_menu_itemid' => $configured, 'sef_ids' => $noIds];
        foreach (['category' => $category, 'item' => $item] as $view => $expected) {
            $found = (int) ($view === 'item'
                ? $class::getItemRoute('3:text', '7:news', -1, (object) ['id' => 3, 'catid' => 7, 'language' => '*', 'type_id' => 0])
                : $class::getCategoryRoute('7:news', -1));
            if ($found !== $expected) throw new RuntimeException("$name: $view link got menu item $found instead of $expected");
        }
    }
    echo "Menu item of category and item links passed\n";
}
