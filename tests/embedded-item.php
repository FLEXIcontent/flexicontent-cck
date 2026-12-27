<?php
/** Exercise the visibility checks used by embedded item layouts. */
define('_JEXEC', 1);
require __DIR__ . '/../site/classes/helpers/html.php';

class flexicontent_cats
{
    public static $path;
    public function __construct(private $id) {}
    public function getParentlist() { return $this->id === 7 ? self::$path : []; }
}

class EmbeddedItemFixture extends flexicontent_html
{
    public static function visible($item, $levels = [1])
    {
        return parent::canEmbedItem($item, $levels);
    }
}

$checks = 0;
$check = static function ($condition, $label) use (&$checks) {
    if (!$condition) throw new RuntimeException($label);
    ++$checks;
};
$item = (object) [
    'state' => '1', 'catid' => 7, 'publication_scheduled' => 0, 'publication_expired' => 0,
    'parameters' => new class {
        public $visible = true;
        public function get($key) { return $key === 'access-view' && $this->visible; }
    },
];
$category = (object) ['published' => '1', 'access' => '1'];
$parent = clone $category;
flexicontent_cats::$path = [$category, $parent];
$check(!EmbeddedItemFixture::visible(false), 'Missing item');
$check(EmbeddedItemFixture::visible($item), 'Published item');
$item->parameters->visible = false;
$check(!EmbeddedItemFixture::visible($item), 'Item view level');
$item->parameters->visible = true;
foreach (['state' => 0, 'publication_scheduled' => 1, 'publication_expired' => 1] as $property => $value) {
    $other = clone $item;
    $other->$property = $value;
    $check(!EmbeddedItemFixture::visible($other), $property);
}
$item->state = -5;
$check(EmbeddedItemFixture::visible($item), 'In-progress item');
$parent->access = 2;
$check(!EmbeddedItemFixture::visible($item), 'Restricted parent');
$check(EmbeddedItemFixture::visible($item, [1, 2]), 'Allowed parent');
$parent->published = 0;
$check(!EmbeddedItemFixture::visible($item, [1, 2]), 'Unpublished parent');
flexicontent_cats::$path = [];
$check(!EmbeddedItemFixture::visible($item), 'Missing category path');

$check(flexicontent_html::escapeShortcodes('a {flexi_field:1 item:2} {FLEXI_link:item id:3}x{/flexi_link} {other}')
    === 'a &#123;flexi_field:1 item:2} &#123;flexi_link:item id:3}x&#123;/flexi_link} {other}', 'Shortcodes of visitors stay text');

// The plugin: which shortcodes of a page are replaced, with its own pattern and its own check of the request
$plugin = file_get_contents(dirname(__DIR__) . '/plugins/system/flexisyspro/flexisyspro.php');
preg_match('/^\t+\$regex_full = .*?;/ms', $plugin, $code);
eval($code[0]);
preg_match('/\$plain   = .*?\};\s*\$request = [^;]+;/s', $plugin, $code);
$replaced = static function ($html, $uri = '/', array $post = []) use ($regex_full, $code) {
    $_SERVER['REQUEST_URI'] = $uri;
    $_POST = $post;
    eval($code[0]);
    preg_match_all($regex_full, $html, $matches);
    return array_values(array_filter($matches[0], static fn($text) => stripos($request, $plain($text)) === false));
};
$link = '{flexi_link:item id:5 linktext:"More: a+b"}';
$check($replaced("<p>$link</p> {flexi_field:text item:5 method:display}") === [$link, '{flexi_field:text item:5 method:display}'], 'Shortcodes of an author');
$check($replaced('{flexi_item:5} {flexi_item: 5 } {flexi_item:5  } {flexi_item:5 ilayout:grid}') === ['{flexi_item:5}', '{flexi_item: 5 }', '{flexi_item:5  }', '{flexi_item:5 ilayout:grid}'], 'An item with and without a layout');
$check($replaced("<p>{flexi_item:5} text $link</p>") === ['{flexi_item:5}', $link], 'The text after a short shortcode is kept');
$check($replaced('{flexi_item:profile} {flexi_field:5} {flexi_link:item} text }') === [], 'Incomplete shortcodes stay text');
$check($replaced('<input value="{flexi_item:5}">', '/list?filter=%7Bflexi_item:5%7D') === [], 'Short shortcode of the visitor');
$check($replaced("<p>$link</p>", '/list?filter=garden') === [$link], 'Shortcodes of an author on a page with a search');
$check($replaced("<input value=\"$link\">", '/list?filter=' . urlencode($link)) === [], 'Shortcode of the visitor, spaces as +');
$check($replaced("<input value=\"$link\">", '/list?filter=' . rawurlencode($link)) === [], 'Shortcode of the visitor, spaces as %20');
$check($replaced('<input value="' . htmlspecialchars($link) . '">', '/', ['a' => ['b' => $link]]) === [], 'Shortcode of the visitor in a form');
$check($replaced('<a href="/list?filter={flexi_link:item%20id:5}&amp;start=10" class="x">2</a> <a href="/{a}">') === [], 'A shortcode does not go beyond its end');

// Links to a target that is not shown: a link around own text keeps its pair of tags, a label of its own leaves nothing
$from = strpos($plugin, 'foreach ($link_full_texts as $i => $full_text)');
$render = substr($plugin, $from, strpos($plugin, "'</a>', \$html);", $from) - $from) . "'</a>', \$html);";
$links = static function ($html, array $link_full_texts, array $link_texts, array $link_html = []) use ($render) {
    $self = new class { public $params; public function __construct() { $this->params = $this; } public function get($name, $default) { return $default; } };
    return (function () use ($render, $html, $link_full_texts, $link_texts, $link_html) { eval($render); return $html; })->call($self);
};
$pair = '{flexi_link:item id:5 linktext:_noclose_}';
$check($links("$pair<b>words</b>{/flexi_link} after", [$pair], ['_noclose_']) === '<a><b>words</b></a> after', 'Hidden link around own text');
$check($links("$pair<b>words</b>{/flexi_link} after", [$pair], ['_noclose_'], [$pair => '<a href="/x" >']) === '<a href="/x" ><b>words</b></a> after', 'Public link around own text');
foreach (['_noclose_ notes', 'notes', '_title_', null] as $text) {
    $label = '{flexi_link:item id:5' . ($text === null ? '' : ' linktext:"' . $text . '"') . '}';
    $check($links("$label after", [$label], $text === null ? [] : [$text]) === ' after', 'Hidden link with the label ' . $text);
}

// Fields and links of shortcodes: the same rule for many items
define('JPATH_SITE', sys_get_temp_dir() . '/fc-embedded-' . bin2hex(random_bytes(6)));
$dir = JPATH_SITE . '/components/com_flexicontent/classes';
mkdir($dir, 0700, true);
touch($dir . '/flexicontent.categories.php');
class EmbeddedFactory
{
    public static $user, $rows = [];
    public static function getApplication() { return new self; }
    public static function getContainer() { return new self; }
    public static function getDate() { return new self; }
    public function getIdentity() { return self::$user; }
    public function get($name) { return $this; }
    public function toSql() { return '2026-01-01 00:00:00'; }
    public function getNullDate() { return '0000-00-00 00:00:00'; }
    public function quote($value) { return "'$value'"; }
    public function setQuery($query) { return $this; }
    public function loadObjectList() { return self::$rows; }
}
class_alias(EmbeddedFactory::class, 'Joomla\\CMS\\Factory');
$user = static function ($id, array $rules) {
    return new class($id, $rules) {
        public function __construct(public $id, private $rules) {}
        public function getAuthorisedViewLevels() { return [1]; }
        public function authorise($action, $asset) { return in_array($action, $this->rules, true); }
    };
};
$row = static function (array $values) { return (object) ($values + ['catid' => 7, 'created_by' => 5, 'access' => 1, 'type_access' => null, 'is_current' => 1]); };
EmbeddedFactory::$rows = [$row(['id' => 1]), $row(['id' => 2, 'is_current' => 0]), $row(['id' => 3, 'access' => 2]),
    $row(['id' => 4, 'type_access' => 2]), $row(['id' => 5, 'catid' => 8])];
flexicontent_cats::$path = [$category];
$ids = [1, 2, 3, 4, 5, 0];
try
{
    foreach ([
        ['Guest', 0, [], [1]],
        ['Author without the edit right', 5, [], [1]],
        ['Author', 5, ['core.edit.own'], [1, 2, 3, 4, 5]],
        ['Another user with "Edit own"', 6, ['core.edit.own'], [1]],
        ['Editor', 6, ['core.edit'], [1, 2, 3, 4, 5]],
    ] as [$label, $id, $rules, $expected]) {
        EmbeddedFactory::$user = $user($id, $rules);
        $check(flexicontent_html::getEmbeddableIds($ids) === $expected, $label);
    }
    $check(flexicontent_html::getEmbeddableIds([7, 8], 'cat') === [7], 'Categories');
    $check(flexicontent_html::getEmbeddableIds([]) === [], 'No items');
}
finally
{
    unlink($dir . '/flexicontent.categories.php');
    foreach (['/components/com_flexicontent/classes', '/components/com_flexicontent', '/components', ''] as $path) rmdir(JPATH_SITE . $path);
}
echo "$checks embedded item checks passed\n";
