<?php
class Factory {
    public static function getContainer() { return new self; }
    public function get($class) { return $this; }
    public function setQuery($sql) {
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
// Intercept the fallback to check when the router should delegate to the regular menu lookup.
$code = preg_replace('/(?:require_once __DIR__ .*?;|\$menu_item_id = FlexicontentHelperRoute::getItemRoute.*?;)/', 'return null;', $code);
eval('class Router { public ' . substr($code, strlen('private ')) . '}');
$fc_list_items = [5 => (object) ['catid' => 9]];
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
