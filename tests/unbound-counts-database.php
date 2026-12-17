<?php
// Execute the model method on the same fixtures in MySQL and MariaDB.
namespace Joomla\CMS {
    class Factory {
        public static $app;
        static function getApplication() { return self::$app; }
    }
}
namespace {
    define('FLEXI_J16GE', true);
    define('FLEXI_CAT_EXTENSION', 'com_content');
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(
        getenv('FC_AUTOCOMPLETE_TEST_HOST') ?: '127.0.0.1',
        getenv('FC_AUTOCOMPLETE_TEST_USER') ?: 'root',
        getenv('FC_AUTOCOMPLETE_TEST_PASSWORD') ?: '',
        getenv('FC_AUTOCOMPLETE_TEST_DATABASE') ?: throw new RuntimeException('Set FC_AUTOCOMPLETE_TEST_DATABASE'),
        (int) (getenv('FC_AUTOCOMPLETE_TEST_PORT') ?: 3306),
        getenv('FC_AUTOCOMPLETE_TEST_SOCKET') ?: null
    );
    $prefix = 'unbound_' . bin2hex(random_bytes(5)) . '_';
    $db->query("CREATE TEMPORARY TABLE {$prefix}content (id INT PRIMARY KEY, catid INT, title TEXT, introtext TEXT,
        `fulltext` TEXT, created INT, created_by INT, modified INT, modified_by INT, version INT, state INT, language TEXT)");
    $db->query("CREATE TEMPORARY TABLE {$prefix}categories (id INT PRIMARY KEY)");
    $db->query("CREATE TEMPORARY TABLE {$prefix}flexicontent_items_ext (item_id INT PRIMARY KEY)");
    $db->query("INSERT INTO {$prefix}categories VALUES (10)");
    $db->query("INSERT INTO {$prefix}content (id,catid) VALUES (1,10),(2,10),(3,20),(4,20),(5,30),(6,NULL)");
    $db->query("INSERT INTO {$prefix}flexicontent_items_ext VALUES (1),(3),(5),(6)");

    $driver = new class($db, $prefix) {
        public $query, $state = [], $calls = 0;
        function __construct(private $db, private $prefix) {}
        function getSession() { return $this; }
        function get($key, $default = null) { return $this->state[$key] ?? $default; }
        function set($key, $value) { $this->state[$key] = $value; }
        function setQuery($query, $start, $limit) {
            ++$this->calls;
            $this->query = str_replace('#__', $this->prefix, $query) . ($limit ? " LIMIT $limit" : '');
        }
        function loadResult() { return $this->db->query($this->query)->fetch_row()[0]; }
        function loadObjectList() { return $this->db->query($this->query)->fetch_all(MYSQLI_ASSOC); }
    };
    Joomla\CMS\Factory::$app = $driver;
    $source = file_get_contents(dirname(__DIR__) . '/admin/models/items.php');
    $start = strpos($source, 'function getUnboundedItems(');
    $end = strpos($source, 'function fixMainCat(', $start);
    eval('class UnboundModel { public $_db, $cparams; ' . substr($source, $start, $end - $start) . '}');
    $model = new UnboundModel;
    $model->_db = $model->cparams = $driver;
    foreach ([[true,false,2],[false,true,4],[true,true,5],[false,false,0]] as [$ext,$cat,$expected]) {
        $total = $model->getUnboundedItems(1, true, $ext, $cat, true);
        $rows = $model->getUnboundedItems(25, false, $ext, $cat, true);
        $page = $model->getUnboundedItems(1, false, $ext, $cat, true);
        if ($total !== $expected || count($rows) !== $total || count($page) !== min(1,$total)) {
            throw new RuntimeException('The count must include overlapping errors only once and ignore the bind limit');
        }
    }
    $db->query("INSERT INTO {$prefix}flexicontent_items_ext VALUES (2),(4)");
    $db->query("UPDATE {$prefix}content SET catid=10");
    foreach ([true,false] as $ext) {
        if ($model->getUnboundedItems(25,true,$ext,!$ext) !== 0) throw new RuntimeException('Recheck a positive count');
        $calls = $driver->calls;
        $model->getUnboundedItems(25,true,$ext,!$ext);
        if ($driver->calls !== $calls) throw new RuntimeException('A zero must stay cached');
        $model->getUnboundedItems(25,true,$ext,!$ext,true);
        if ($driver->calls !== $calls+1) throw new RuntimeException('A forced recount must run');
    }
    echo "Unbound counts, repair lists, limits and session checks passed\n";
}
