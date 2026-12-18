<?php
class MultilingualSite { public static function isEnabled() { return true; } }
class_alias(MultilingualSite::class, 'Joomla\CMS\Language\Multilanguage');
class Factory {
    public static $lookups = 0;
    public function loadObject() { return (object) ['catid' => 9, 'alias' => 'titre', 'language' => 'fr-FR']; }
    public static function getApplication() { return new self; }
    public function getMenu(...$args) { return $this; }
    public function getItem($id) { return $id ? (object) ['id' => $id] : null; }
    public static function getContainer() { return new self; }
    public function get($class) { return $this; }
    public function setQuery($sql) {
        if ($sql === 'SELECT catid, alias, language FROM #__content WHERE id = 6') {
            ++self::$lookups;
            return $this;
        }
        if (!str_contains($sql, 'itemid = 5') || !str_contains($sql, 'IN (10,11,12)')) {
            throw new RuntimeException("Wrong assignment scope: $sql");
        }
        return $this;
    }
    public function loadColumn() { return [11, 12]; }
}
class ComponentHelper {
    public static function getParams($name) { return new self; }
    public function get($key, $default) { return 0; }
}
$src = file_get_contents(dirname(__DIR__) . '/site/router.php');
$start = strpos($src, 'private function _verifyItemQuery');
$code = substr($src, $start, strpos($src, "\n\t}", $start) + 3 - $start);
class FlexicontentHelperRoute {
    public static $calls = [];
    public static $known;
    public static function getKnownItem($id) { return self::$known; }
    public static function getItemRoute($id, $category, $mode, $item = null) {
        if ((int) $id === 6) return ($item->language ?? 'en-GB') === 'fr-FR' ? 8 : 7;
        self::$calls[] = [$id, $category, $mode];
        return 0;
    }
}
// Supply the route helper above while leaving the actual fallback call in the method.
$code = str_replace("require_once __DIR__ . '/helpers/route.php';", '', $code);
eval('class Router { public ' . substr($code, strlen('private ')) . '}');
$fc_list_items = [5 => (object) ['catid' => 9, 'alias' => 'title']];
$globalcats = [9 => (object) ['slug' => '9:a'], 10 => (object) ['slug' => '10:b', 'descendantsarray' => [11, 12]],
    11 => (object) ['slug' => '11:child'], 12 => (object) ['slug' => '12:other']];
$router = new Router;
$menu = (object) ['id' => 3, 'query' => ['cid' => 10, 'rootcatid' => 10]];
foreach (['category', 'item', 'flexicontent'] as $view) {
    $query = ['id' => '5:title', 'cid' => '12:other'];
    $selected = $router->_verifyItemQuery($query, $menu, $view);
    if ($view === 'category' ? ($selected !== $menu || $query['cid'] !== '12:other') : $selected !== null) {
        throw new RuntimeException("Incorrect secondary assignment for $view");
    }
}

$query = ['id' => '5:title', 'Itemid' => 3];
$router->_verifyItemQuery($query, $menu, 'item');
if (end(FlexicontentHelperRoute::$calls) !== ['5:title', null, -1] || isset($query['Itemid'])) {
    throw new RuntimeException('Missing category or menu was replaced with an unrelated default');
}
$query = ['id' => 5];
$router->_verifyItemQuery($query, $menu, 'category');
if ($query['cid'] !== '11:child') throw new RuntimeException('Expected the lowest assigned child ID');
if ($query['id'] !== '5:title') throw new RuntimeException('Cached alias lost for numeric secondary-category link');

// A listing may supply a category and alias without the item's language.
foreach (['fr-FR' => 0, '' => 1] as $language => $lookups) {
    $row = (object) ['id' => 6, 'catid' => 9, 'alias' => 'titre'];
    if ($language) $row->language = $language;
    FlexicontentHelperRoute::$known = $row;
    $query = ['id' => 6];
    $router->_verifyItemQuery($query, null, null);
    if ($query['Itemid'] !== 8 || $query['id'] !== '6:titre' || Factory::$lookups !== $lookups) {
        throw new RuntimeException('Wrong language or unnecessary lookup for cached article');
    }
}
