<?php
// Favourites are items (type 0) and categories (type 1): a favourite category with the same number is not a favourite item.
namespace Joomla\CMS\Layout {
    class LayoutHelper {
        static $data;
        static function render($layout, $data) { self::$data = $data; return ''; }
    }
}
namespace {
    $root = dirname(__DIR__);
    $check = function ($ok, $message) { if (!$ok) throw new RuntimeException($message); };
    /** The code between two marks of a file */
    $part = function ($file, $from, $to) use ($root) {
        $source = str_replace("\r\n", "\n", file_get_contents("$root/$file"));
        $start = strpos($source, $from);
        $end = $start === false ? false : strpos($source, $to, $start);
        if ($end === false) throw new RuntimeException("Code of $file missing");
        return substr($source, $start, $end - $start);
    };
    class FakeUser { function get($name) { return 5; } }
    class flexicontent_favs { static function guestItems() { return []; } }

    // User 5: items 1 and 3 and categories 2 and 3 are favourites. User 6: category 1
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $reset = function () use ($pdo) {
        $pdo->exec("DROP TABLE IF EXISTS favourites; CREATE TABLE favourites (id INTEGER PRIMARY KEY, itemid INTEGER, userid INTEGER, type INTEGER);
            INSERT INTO favourites (itemid, userid, type) VALUES (1, 5, 0), (3, 5, 0), (2, 5, 1), (3, 5, 1), (1, 6, 1)");
    };
    $pdo->exec("CREATE TABLE content (id INTEGER PRIMARY KEY, title, catid); INSERT INTO content VALUES (1, 'a', 1), (2, 'b', 1), (3, 'c', 1), (4, 'd', 1);
        CREATE TABLE users (id INTEGER, block INTEGER); INSERT INTO users VALUES (5, 0), (6, 0);
        CREATE TABLE categories (id INTEGER, extension, lft INTEGER, rgt INTEGER); INSERT INTO categories VALUES (1, 'com_content', 2, 3)");
    $reset();
    class FakeDb {
        public $sql, $pdo;
        function setQuery($sql) { $this->sql = str_replace(['#__flexicontent_', '#__'], '', $sql); return $this; }
        function execute() { $this->pdo->exec($this->sql); }
        function loadResult() { return $this->pdo->query($this->sql)->fetchColumn(); }
        function loadObjectList() { return $this->pdo->query($this->sql)->fetchAll(PDO::FETCH_OBJ); }
        function quote($text) { return $this->pdo->quote($text); }
    }
    $db = new FakeDb;
    $db->pdo = $pdo;
    $ids = fn($join, $where) => implode(',', $db->setQuery("SELECT DISTINCT i.id FROM content AS i $join WHERE $where ORDER BY i.id")->pdo->query($db->sql)->fetchAll(PDO::FETCH_COLUMN));

    // The favourites page
    preg_match("/' (LEFT JOIN #__flexicontent_favourites AS fav [^']*)'/", file_get_contents("$root/site/models/favourites.php"), $m);
    $check($ids($m[1] ?? '', 'fav.userid = 5') === '1,3', 'Favourites page: wrong items');

    // The module: only favourites, no favourites
    $code = $part('modules/mod_flexicontent/helper.php', "if (\$method_curuserfavs === 1 || ", '// All Items regardless of being favoured');
    $user = new FakeUser;
    foreach ([2 => '1,3', 1 => '2,4'] as $method_curuserfavs => $expected) {
        $where = '1 = 1';
        eval($code);
        $check($ids($join_favs, $where) === $expected, "Module, favourites option $method_curuserfavs: wrong items");
    }

    // Users who are told about a changed item
    eval('class ItemModel { public $_db, $_id = 0; ' . $part('admin/models/parentclassitem.php', 'function getSubscribersCount(', "\n\t}") . "\n}}");
    $model = new ItemModel;
    $model->_db = $db;
    $check([(int) $model->getSubscribersCount(1), (int) $model->getSubscribersCount(2), (int) $model->getSubscribersCount(3)] === [1, 0, 1], 'Wrong number of subscribers');

    // Statistics
    define('FLEXI_CAT_EXTENSION', 'com_content');
    define('FLEXI_LFT_CATEGORY', 1);
    define('FLEXI_RGT_CATEGORY', 4);
    eval('class StatsModel { public $_db; ' . $part('admin/models/stats.php', 'function getFavoured(', "\n\t}") . "\n}}");
    $model = new StatsModel;
    $model->_db = $db;
    $found = array_column($model->getFavoured(), 'favnr', 'id');
    ksort($found);
    $check($found == [1 => 1, 3 => 1], 'Statistics: wrong numbers ' . json_encode($found));

    // Deleting items keeps the favourite categories
    $code = $part('admin/models/items.php', "\$query = 'DELETE FROM #__flexicontent_favourites'", "\n\n");
    (function ($cid_list) use ($code) { eval($code); })->call($model, '2,3');
    $check($pdo->query("SELECT group_concat(type || ':' || itemid) FROM (SELECT * FROM favourites WHERE userid = 5 ORDER BY id)")->fetchColumn() === '0:1,1:2,1:3', 'Deleting items: wrong favourites left');

    // The heart and the list of users of a category
    eval('class Hearts { ' . $part('site/classes/helpers/html.php', 'static function favoured_userlist(', "\n\t}") . "\n}\n"
        . $part('site/classes/helpers/html.php', 'static function favicon(', "\n\t}") . "\n}}");
    $value = 1;
    foreach (['favicon', 'favoured_userlist'] as $method) foreach (['item', 'category'] as $type) {
        $record = (object) ['id' => 3];
        $method === 'favicon' ? Hearts::favicon(null, $value, $record, $type) : Hearts::favoured_userlist(null, $record, $value, $type);
        $check($type === (\Joomla\CMS\Layout\LayoutHelper::$data['type'] ?? null), "$method: a $type is shown as another type");
    }
    echo "Favourite items and categories passed\n";
}
