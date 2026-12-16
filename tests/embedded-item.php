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
echo "$checks embedded item checks passed\n";
