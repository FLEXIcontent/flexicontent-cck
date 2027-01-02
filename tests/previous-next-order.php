<?php
// The previous / next links follow the order of the category list that the visitor saw, also at the ends of the saved part of the list.
namespace Joomla\CMS {
    class Factory {
        public static $app, $db;
        static function getApplication() { return self::$app; }
        static function getContainer() { return new self; }
        function get($name) { return self::$db; }
    }
}
namespace Joomla\Database { interface DatabaseInterface {} }
namespace {
    use Joomla\CMS\Factory;
    use Joomla\Database\DatabaseInterface;

    define('_JEXEC', 1);
    define('FLEXI_CACHE', 0);
    require_once dirname(__DIR__) . '/site/classes/helpers/db.php';
    define('JPATH_SITE', '');
    define('DS', '/');
    const ITEMS = 230;

    class Values {
        public $values = [];
        function get($name, $default = null) { return $this->values[$name] ?? $default; }
        function set($name, $value) { $this->values[$name] = $value; }
    }
    class App {
        public $input, $state = [];
        function __construct() { $this->input = new Values; }
        function getUserState($name, $default = null) { return $this->state[$name] ?? $default; }
        function setUserState($name, $value) { $this->state[$name] = $value; }
    }
    class Db {
        public $lists = 0, $order;
        function setQuery($order) { $this->order = $order; return $this; }
        function loadColumn() { $this->lists++; return items($this->order); }
    }
    // The configured order is by title, the menu item of the category orders by a field
    class FlexicontentModelCategory {
        public $mergeMenuParams = false, $params, $_id = 5;
        static $menu = [];
        function getCategory() { $this->params = new Values; $this->params->values = ($this->mergeMenuParams ? self::$menu : []) + ['orderby' => 'title', 'orderby_2nd' => 'alpha']; }
        function &getParams() { return $this->params; }
        function _buildQuery() {
            $order = [1 => '', 2 => ''];
            foreach ([1 => '', 2 => '_2nd'] as $level => $sfx) {
                $order[$level] = $this->params->get('orderbycustomfield' . $sfx, 1) && $this->params->get('orderbycustomfieldid' . $sfx) ? 'field' : $this->params->get('orderby' . $sfx);
            }
            if ($order[2] === 'default') $order[2] = '';
            return $this->remember($order);
        }
        function remember($order) {
            // Use the real category model's state writer, including field and menu identity.
            $source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/site/models/category.php'));
            $start = strpos($source, 'if ($this->_id)', strpos($source, '$orderby = $this->_buildItemOrderBy($order)'));
            $end = strpos($source, '// Set order array', $start);
            $app = Factory::getApplication(); $jinput = $app->input; $params = $this->params; $option = 'com_flexicontent';
            eval(substr($source, $start, $end - $start));
            return $app->getUserState('com_flexicontent.5.nav_orderby');
        }
    }
    function items($order) {
        $ids = range(1001, 1000 + ITEMS);
        if ($order[1] === 'title') return $ids;
        if ($order[1] === 'rtitle') return array_reverse($ids);
        usort($ids, fn($a, $b) => [$a * 7 % 11, $a] <=> [$b * 7 % 11, $b]);
        if ($order[1] === 'reverse-field' || ($order['fields'][1][0] ?? 0) === 8
            || ($order['fields'][2][2] ?? '') === 'DESC') return array_reverse($ids);
        return $ids;
    }

    $source = file_get_contents(dirname(__DIR__) . '/plugins/flexicontent_fields/fcpagenav/fcpagenav.php');
    $part = function ($from, $to) use ($source) {
        $start = strpos($source, $from);
        $end = strpos($source, $to, (int) $start);
        if (!$start || !$end) throw new RuntimeException("Missing: $from");
        return substr($source, $start, $end - $start);
    };
    $code = $part('$item_count = $app->getUserState(', 'Get category parameters');
    $code = substr($code, 0, strrpos($code, '/**'))
        . $part('First check if location-IDs map', 'Initialize to empty before');
    $code = str_replace('First check if location-IDs map', '/** First check', $code);
    $code = substr($code, 0, strrpos($code, '/**'));
    $links = $part("\$prev_id = (\$location - 1) >= 0", '$ids = array();');
    $list = $part('function getItemList(', 'Retrieve subcategory ids');
    $list = preg_replace('~require_once[^;]*;~', '', substr($list, 0, strrpos($list, '/**')));
    eval('use Joomla\Database\DatabaseInterface; class PageNav { ' . $list . ' }
        class PageNavRun extends PageNav { function neighbours($item) {
            $app = Joomla\CMS\Factory::getApplication(); $option = "com_flexicontent"; $cid = 5; $user = (object) ["id" => 0]; $loop_prevnext = 1; $prev_id = $next_id = null;
            ' . $code . '
            if ($location === false) return null;
            ' . $links . '
            return [$prev_id, $next_id];
        } }');

    set_error_handler(function ($type, $message) { throw new RuntimeException($message); });
    $nav = new PageNavRun;
    $check = function ($name, $order, $places) use ($nav) {
        $ids = items([1 => $order]);
        foreach ($places as $place) {
            $found = $nav->neighbours((object) ['id' => $ids[$place]]);
            $expected = [$ids[($place + ITEMS - 1) % ITEMS], $ids[($place + 1) % ITEMS]];
            if ($found !== $expected) throw new RuntimeException("$name, item " . ($place + 1) . ': ' . json_encode($found) . ' instead of ' . json_encode($expected));
        }
    };
    $visit = function ($order) { (new FlexicontentModelCategory)->remember([1 => $order, 2 => '']); };
    $menu = function ($id, array $settings) {
        Factory::$app->input->set('Itemid', $id);
        FlexicontentModelCategory::$menu = $settings;
        $model = new FlexicontentModelCategory;
        $model->mergeMenuParams = true;
        $model->getCategory();
        $model->_buildQuery();
    };

    Factory::$app = new App;
    Factory::$db = new Db;
    $check('configured order', 'title', [0, 1, 2, 98]);
    if (Factory::$db->lists !== 1) throw new RuntimeException('The saved part of the list is not used');
    $check('ends of the saved part', 'title', [99, 100, 150, 200, 101, 100, 50, ITEMS - 1, 0]);
    $visit('rtitle');
    $check('order chosen by the visitor', 'rtitle', [0, 1, 60, ITEMS - 1]);
    $visit('title');
    $check('other order in the same session', 'title', [0, 1, 60]);

    Factory::$app = new App;
    FlexicontentModelCategory::$menu = ['orderbycustomfieldid' => 3];
    $check('order of the menu item', 'field', [0, 5, 99, 100, ITEMS - 1]);
    $visit('rtitle');
    $check('order chosen by the visitor, menu item with a field order', 'rtitle', [0, 5, 99, 100]);
    $lists = Factory::$db->lists;
    $visit('rtitle');
    $check('list opened again', 'rtitle', [101, 102, 103]);
    if (Factory::$db->lists !== $lists) throw new RuntimeException('The saved part of the list was built again');
    if ($nav->neighbours((object) ['id' => 5]) !== null) throw new RuntimeException('An item that is not in the list has links');
    $menu(11, ['orderbycustomfieldid' => 3]);
    $check('first menu', 'field', [20]);
    $menu(12, ['orderbycustomfieldid' => 8]);
    $check('second menu', 'reverse-field', [ITEMS - 21]);
    $menu(12, ['orderbycustomfieldid' => 3]);
    $check('same menu, different field', 'field', [20]);
    $menu(12, ['orderbycustomfieldid' => 3, 'orderbycustomfieldid_2nd' => 6, 'orderbycustomfielddir_2nd' => 'DESC']);
    $check('secondary field', 'reverse-field', [ITEMS - 21]);
    $menu(12, ['orderbycustomfieldid' => 3, 'orderbycustomfieldid_2nd' => 6, 'orderbycustomfielddir_2nd' => 'ASC']);
    $check('reverse secondary direction', 'field', [20]);
    $lists = Factory::$db->lists;
    $menu(12, ['orderbycustomfieldid' => 3, 'orderbycustomfieldid_2nd' => 6, 'orderbycustomfieldint_2nd' => 2]);
    $check('secondary comparison type', 'field', [20, 21]);
    if (Factory::$db->lists !== $lists + 1) throw new RuntimeException('Changed comparison type must rebuild once');
    $visit('rtitle');
    $check('override before direct visit', 'rtitle', [10]);
    Factory::$app->input->set('Itemid', 13);
    FlexicontentModelCategory::$menu = ['orderbycustomfieldid' => 3];
    $check('direct item under another menu', 'field', [20]);
    echo "Previous and next links passed\n";
}
