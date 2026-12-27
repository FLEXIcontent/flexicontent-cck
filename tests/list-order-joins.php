<?php
// Orders "configured (reverse)" and "download hits": the tag, favourites and search lists must join the tables that the order names.
namespace Joomla\CMS\Component { class ComponentHelper {} }
namespace {
    define('_JEXEC', 1);
    require dirname(__DIR__) . '/site/classes/helpers/db.php';

    class ListParams {
        public $values;
        function __construct($values) { $this->values = $values; }
        function get($name, $default = null) { return $this->values[$name] ?? $default; }
    }
    class ListModel {
        public $_params;
        function run($code, $order) {
            $params = $this->_params;
            $orderby_join = $orderby_col = '';
            eval($code);
            return $orderby_join;
        }
    }
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE content (id INTEGER PRIMARY KEY, title, catid);
        CREATE TABLE cats_item_relations (catid, itemid, ordering);
        CREATE TABLE fields_item_relations (item_id, field_id, value TEXT, value_integer);
        CREATE TABLE files (id INTEGER, hits);
        INSERT INTO content VALUES (1, 'a', 9), (2, 'b', 9), (3, 'c', 9);
        INSERT INTO cats_item_relations VALUES (9, 1, 1), (9, 2, 2), (9, 3, 3), (8, 1, 7);
        INSERT INTO fields_item_relations VALUES (1, 40, '101', 101), (2, 40, '102', 102), (2, 40, '103', 103), (3, 40, '104', 104);
        INSERT INTO files VALUES (101, 5), (102, 30), (103, 20), (104, 20)");

    $field = fn($sfx) => ['orderbycustomfieldid' . $sfx => 40, 'orderbycustomfieldint' . $sfx => '4', 'orderbycustomfielddir' . $sfx => 'DESC'];
    $cases = [
        'configured' => [['order', ''], [], '1,2,3'],
        'configured (reverse)' => [['rorder', ''], [], '3,2,1'],
        'configured (reverse) as second order' => [['alpha', 'rorder'], [], '1,2,3'],
        'download hits' => [['field', ''], $field(''), '2,3,1'],
        'download hits as second order' => [['alpha', 'field'], $field('_2nd'), '1,2,3'],
        'download hits, chosen by the visitor' => [['custom:40:file_hits:ASC', ''], [], '1,3,2'],
        'download hits, chosen by the visitor as second order' => [['alpha', 'custom:40:file_hits:DESC'], [], '1,2,3'],
        'a number field' => [['custom:40:int:DESC', ''], [], '3,2,1'],
    ];
    foreach (['site/models/tags.php', 'site/models/favourites.php', 'site/models/category.php', 'plugins/search/flexiadvsearch/flexiadvsearch.php'] as $file) {
        $source = file_get_contents(dirname(__DIR__) . '/' . $file);
        $start = strpos($source, '// Create JOIN for ordering items by a custom field (Level 1)');
        $last = strpos($source, '// Create JOIN for ordering items by their ordering attribute', $start);
        // The category list always joins the order of its own category
        $end = $last ? strpos($source, '}', $last) + 1 : strpos($source, "// Create JOIN for ordering items by author's name", $start);
        $code = substr($source, $start, $end - $start);
        foreach ($cases as $name => [$orders, $params, $expected]) {
            if (!$last && array_intersect($orders, ['order', 'rorder'])) continue;
            $model = new ListModel;
            $model->_params = new ListParams($params);
            $order = [1 => $orders[0], 2 => $orders[1]];
            $by = [];
            foreach ([1 => '', 2 => '_2nd'] as $level => $sfx) {
                if ($order[$level] === '') continue;
                $column = $direction = '';
                $parameters = $model->_params;
                $key = $order[$level];
                flexicontent_db::_getOrderByClause($parameters, $key, 'i', 'rel', $column, $direction, $sfx);
                $by[] = $column . ' ' . $direction;
            }
            $sql = 'SELECT i.id FROM content AS i' . str_replace(['#__flexicontent_', '#__'], '', $model->run($code, $order))
                . ' GROUP BY i.id ORDER BY ' . implode(', ', $by);
            try {
                $found = implode(',', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN));
            } catch (PDOException $e) {
                throw new RuntimeException("$file, $name: " . $e->getMessage());
            }
            if ($found !== $expected) throw new RuntimeException("$file, $name: $found instead of $expected");
        }
    }
    echo "Joins of the list orders passed\n";
}
