<?php
// The feed of the directory view: every category, also the first, has its own title, text and number of items.
namespace Joomla\CMS\Document\Feed { class FeedItem { public $title, $link, $description, $date; } }
namespace Joomla\CMS\Router { class Route { static function _($url) { return $url; } } }
namespace {
    define('DS', '/');
    define('FLEXI_J16GE', true);
    class FlexicontentHelperRoute { static function getCategoryRoute($slug) { return 'category/' . $slug; } }
    class flexicontent_html {
        static function striptagsandcut($text, $length) { return strip_tags($text); }
        static function extractimagesrc($cat) { return preg_match('#src="([^"]+)"#', $cat->introtext, $m) ? $m[1] : ''; }
    }
    class flexicontent_images {
        static function phpThumbURL($config, $a, $b) { return 'thumb/' . $config['src']; }
        static function phpThumbFormat($src) { return 'jpg'; }
    }
    class FakeValues {
        function __construct(public $values = []) {}
        function get($name, $default = null) { return $this->values[$name] ?? $default; }
    }
    class FakeFeed { public $items = []; function addItem($item) { $this->items[] = $item; } }
    set_error_handler(function ($level, $message) {
        if (error_reporting() & $level) throw new RuntimeException($message);
        return true;
    });

    $source = file_get_contents(dirname(__DIR__) . '/site/views/flexicontent/view.feed.php');
    $start = strpos($source, 'foreach ( $cats as $cat )');
    $end = strpos($source, '$doc->addItem( $item );', (int) $start);
    if (!$start || !$end) throw new RuntimeException('Loop of the directory feed missing');
    $loop = substr($source, $start, strpos($source, '}', $end) + 1 - $start);
    $view = new class { function escape($text) { return htmlspecialchars($text); } };
    foreach ([[0, 0], [1, 0], [1, 1]] as [$feed_use_image, $show]) {
        $cats = [];
        foreach ([1 => 4, 2 => 20, 3 => 0] as $id => $total) {
            $cats[] = (object) ['id' => $id, 'title' => "Category $id", 'slug' => "$id:cat", 'description' => "<img src=\"$id.jpg\">Text $id", 'assigneditems' => $total];
        }
        $doc = new FakeFeed;
        (function () use ($loop, $cats, $doc, $feed_use_image, $show) {
            $app = new FakeValues;
            $params = new FakeValues(['show_description_image' => $show]);
            $feed_summary_cut = 200;
            $feed_image_width = $feed_image_height = $feed_image_method = 1;
            eval($loop);
        })->call($view);
        foreach ([1 => 4, 2 => 20, 3 => 0] as $id => $total) {
            $item = $doc->items[$id - 1];
            $text = $show ? "<a href='category/$id:cat'><img src='thumb/$id.jpg' alt='Category $id' title='Category $id' align='left'/></a><p>Text $id</p>" : "Text $id";
            if ([$item->title, $item->link, $item->description] !== ["Category $id ($total)", "category/$id:cat", $text]) {
                throw new RuntimeException("Category $id, images $feed_use_image $show: $item->title, $item->description");
            }
        }
    }
    echo "Feed of the directory view passed\n";
}
