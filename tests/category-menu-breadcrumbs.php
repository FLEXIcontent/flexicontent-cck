<?php
/** Category and item views should only append the part of the category path missing from the menu. */
$root = dirname(__DIR__);
$source = file_get_contents($root . '/site/classes/flexicontent.categories.php');
if (!preg_match('/public static function getPathwayDepth\(.*?\n\t\}/s', $source, $match))
{
	throw new RuntimeException('Missing category pathway method');
}
eval('class PathFixture { ' . $match[0] . ' }');

final class CategoryMenuFixture
{
	public $id = 18, $values = [], $entries = [];
	public $query = ['option' => 'com_flexicontent', 'view' => 'category', 'cid' => 5];
	public function getParams() { return $this; }
	public function get($key, $default) { return $this->values[$key] ?? $default; }
	public function getPathway() { return $this->entries; }
}

$menu = new CategoryMenuFixture;
$params = new CategoryMenuFixture;
$parents = [(object) ['id' => 5, 'title' => 'News'], (object) ['id' => 7, 'title' => 'News']];
$check = static function ($expected, $case) use ($menu, $params, $parents) {
	$actual = PathFixture::getPathwayDepth($parents, $menu, $menu, $params);
	if ($actual !== $expected) throw new RuntimeException($case . ' got ' . $actual);
};
$check(0, 'Empty menu path');
$menu->entries = [(object) ['link' => 'index.php?Itemid=180']];
$check(0, 'Different menu ID starting with the same digits');
$menu->entries[0]->link = 'index.php?option=com_flexicontent&view=category&cid=5&Itemid=18';
$check(1, 'Keep the identically named child');
$menu->query['layout'] = 'author';
$check(0, 'An author menu filters by category but does not supply a category breadcrumb');
$menu->values['item_depth'] = 2;
$params->values['item_depth'] = 1;
$check(1, 'Keep the original path depth under a layout menu');
$params->values = [];
$menu->query['layout'] = 'tags';
$check(0, 'Tag menus also keep the category path');
$menu->query['layout'] = '';
$menu->values = [];
$check(1, 'An empty layout is still a category menu');
$menu->values['item_depth'] = 2;
$check(2, 'Respect the category menu depth on an item');
$menu->values = [];
$params->values = ['default_menu_itemid' => 18];
$check(0, 'Default menu breadcrumb removed by the component');
$params->values['default_menuitem_nopathway'] = 0;
$check(1, 'Default menu breadcrumb kept');
$menu->query['cid'] = 7;
$check(2, 'Menu targets the leaf category');
$menu->query['cid'] = 9;
$check(0, 'Unrelated menu category');
$menu->query['cid'] = 5;
$menu->query['option'] = 'com_content';
$check(0, 'Different component');

foreach (['admin/views/item/view.html.php', 'site/views/category/view.html.php'] as $view)
{
	if (!str_contains(file_get_contents($root . '/' . $view), 'flexicontent_cats::getPathwayDepth(')) throw new RuntimeException($view);
}
echo "Category and item breadcrumb checks passed\n";
