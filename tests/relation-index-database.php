<?php
// Run the actual upgrade statement and list methods against connection-local tables.
namespace Joomla\CMS {
    class Factory {
        public static $db;
        static function getApplication() { return self::$db; }
        static function getContainer() { return self::$db; }
    }
}
namespace {
    use Joomla\CMS\Factory;
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn = new mysqli(getenv('FC_AUTOCOMPLETE_TEST_HOST') ?: '127.0.0.1',
        getenv('FC_AUTOCOMPLETE_TEST_USER') ?: 'root', getenv('FC_AUTOCOMPLETE_TEST_PASSWORD') ?: '',
        getenv('FC_AUTOCOMPLETE_TEST_DATABASE') ?: throw new RuntimeException('Set FC_AUTOCOMPLETE_TEST_DATABASE'),
        (int) (getenv('FC_AUTOCOMPLETE_TEST_PORT') ?: 3306), getenv('FC_AUTOCOMPLETE_TEST_SOCKET') ?: null);
    $db = Factory::$db = new class($conn) {
        public $sql, $log = [];
        function __construct(public $conn) {}
        function getIdentity() { return (object) ['id'=>7]; }
        function get($key) { return $this; }
        function setQuery($sql) { $this->sql = str_replace('#__', 'rtest_', $sql); return $this; }
        function execute() { $this->log[] = $this->sql; return $this->conn->query($this->sql); }
        function loadResult() { return $this->execute()->fetch_row()[0] ?? null; }
        function loadObjectList($key) {
            $result = $this->execute();
            $data = [];
            while ($r = $result->fetch_object()) $data[$r->$key] = $r;
            return $data;
        }
    };
    class flexicontent_db {
        static function buildItemOrderBy($p, &$order) { $order = [1=>'title', 2=>'']; return ' ORDER BY i.title'; }
        static function directQuery($query) { return array_values(Factory::$db->setQuery($query)->loadObjectList('id')); }
        static function getOriginalContentItemids($items) {}
    }
    $check = static function ($pass, $what) {
        if (!$pass) throw new RuntimeException($what);
    };
    $q = static fn($sql) => $db->setQuery($sql)->execute();
    $q("CREATE TEMPORARY TABLE #__flexicontent_fields (id INT PRIMARY KEY, field_type VARCHAR(32))");
    $q("CREATE TEMPORARY TABLE #__flexicontent_fields_item_relations (field_id INT, item_id INT, value MEDIUMTEXT, value_integer BIGINT, KEY value_integer(value_integer), KEY raw_value(value(32)))");
    $q("CREATE TEMPORARY TABLE #__content (id INT PRIMARY KEY, title VARCHAR(30), catid INT, created_by INT)");
    $q("CREATE TEMPORARY TABLE #__flexicontent_items_ext (item_id INT PRIMARY KEY, type_id INT)");
    $q("CREATE TEMPORARY TABLE #__flexicontent_cats_item_relations (itemid INT, catid INT)");
    $q("CREATE TEMPORARY TABLE #__categories (id INT PRIMARY KEY, alias VARCHAR(30))");
    $q("INSERT INTO #__flexicontent_fields VALUES (12,'relation'),(13,'text'),(14,'relation')");
    $q("INSERT INTO #__flexicontent_fields_item_relations VALUES
        (12,1,'22:5',NULL),(12,2,'22',99),(12,2,'22:7',22),(12,4,'23:5',22),(13,1,'22',NULL),(14,3,'22:5',22)");
    $q("INSERT INTO #__content VALUES (1,'Z',5,7),(2,'A',5,7),(3,'A',7,8),(4,'B',5,7)");
    $q("INSERT INTO #__flexicontent_items_ext VALUES (1,1),(2,1),(3,2),(4,2)");
    $q("INSERT INTO #__flexicontent_cats_item_relations VALUES (1,5),(2,5),(3,7),(4,5)");
    $q("INSERT INTO #__categories VALUES (5,'news'),(7,'other')");

    $source = file_get_contents(dirname(__DIR__) . '/script.php');
    $start = strpos($source, '$queries[] = "UPDATE IGNORE #__flexicontent_fields_item_relations AS r"');
    $check($start !== false, 'Missing migration');
    $queries = [];
    eval(substr($source, $start, strpos($source, ';', $start) - $start + 1));
    $q($queries[0]);
    $check($conn->affected_rows === 3, 'Repair missing and stale target IDs only');
    $q($queries[0]);
    $check($conn->affected_rows === 0, 'Repeat migration');
    $check((int) $db->setQuery("SELECT COUNT(*) FROM #__flexicontent_fields_item_relations WHERE field_id=13 AND value_integer IS NULL")->loadResult() === 1, 'Unrelated field');
    $q("UPDATE #__flexicontent_fields_item_relations SET value_integer=NULL WHERE field_id=14");

    $source = file_get_contents(dirname(__DIR__) . '/site/classes/flexicontent.fields.php');
    $start = strpos($source, 'static function getItemsList(');
    $end = strpos($source, 'static function createItemsListHTML(', $start);
    eval('use Joomla\Database\DatabaseInterface; class FlexicontentFields { ' . substr($source, $start, $end - $start) . '}');
    $params = new class {
        public $values;
        function get($key, $default = null) { return $this->values[$key] ?? $default; }
    };
    $get = static function ($values, $id = 22, $form = true) use ($params, $db) {
        $params->values = $values + ['reverse_field'=>12,'samelangonly_view'=>0,'onlypublished_view'=>0,'use_publish_dates_view'=>0];
        $options = (object) ['return_items_array'=>2, 'isform'=>$form];
        $db->log = [];
        $items = FlexicontentFields::getItemsList($params, null, (object) [], (object) ['id'=>$id,'created_by'=>7], $options);
        return [array_keys($items), (int) $options->total, (bool) preg_grep('/^SELECT COUNT/', $db->log)];
    };
    $check($get(['itemcount'=>4],22,false) === [[2,1],2,false], 'Below limit, category suffix, repeated link, order');
    $check((bool) preg_grep('/fi_rel.value_integer=22/', $db->log), 'Indexed lookup');
    $check($get(['itemcount'=>2],22,false) === [[2,1],2,true], 'Exactly at display limit');
    $check($get(['itemcount'=>1],22,false) === [[2],2,true], 'Above display limit');
    $check($get(['reverse_scope_category'=>[7]]) === [[],0,false], 'Category filter');
    $check($get(['reverse_scope_types'=>[2]]) === [[],0,false], 'Type filter');
    $check($get(['reverse_field'=>14,'ownedbyuser_view'=>1]) === [[],0,false], 'Ownership');
    $check($get(['reverse_field'=>14]) === [[3],1,false], 'Import with no target ID');
    $check($get([],23) === [[4],1,false], 'Repair a wrong non-null target');

    // A later import can change the raw ID without updating the old non-null number.
    // Field 12 has already been queried in this request and contains no nulls.
    $q("INSERT INTO #__flexicontent_fields_item_relations VALUES
        (12,3,'24:5',23),(12,1,'24',25),(12,2,'240:5',24),(12,4,'024:7',24)");
    $check($get([],23) === [[4],1,false], 'Stale number must not add a false link');
    $check($get([],24) === [[3,4,1],3,false], 'Find raw IDs, suffixed IDs and existing padded IDs without matching a longer ID');
    $check($get([],25) === [[],0,false], 'Stale integer-only match');
    $check($get([],240) === [[2],1,false], 'Longer target remains reachable');
    $check($get(['itemcount'=>2],24,false) === [[3,4],3,true], 'List and count use the same target');
    echo "Reverse relation migration, list, scope, later imports and total tests passed\n";
}
