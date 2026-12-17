<?php
// Use real SQL and a fresh copy of each method's request-local state for every scenario.
namespace Joomla\CMS\Component {
    class ComponentHelper { static function getParams($name) { return null; } }
}
namespace {
    define('FLEXI_J16GE', true);
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(
        getenv('FC_AUTOCOMPLETE_TEST_HOST') ?: '127.0.0.1',
        getenv('FC_AUTOCOMPLETE_TEST_USER') ?: 'root',
        getenv('FC_AUTOCOMPLETE_TEST_PASSWORD') ?: '',
        getenv('FC_AUTOCOMPLETE_TEST_DATABASE') ?: throw new RuntimeException('Set FC_AUTOCOMPLETE_TEST_DATABASE'),
        (int) (getenv('FC_AUTOCOMPLETE_TEST_PORT') ?: 3306),
        getenv('FC_AUTOCOMPLETE_TEST_SOCKET') ?: null
    );
    $prefix = 'integrity_' . bin2hex(random_bytes(5)) . '_';
    $driver = new class($db, $prefix) {
        public $sql, $writes = 0;
        function __construct(private $db, private $prefix) {}
        function getPrefix() { return $this->prefix; }
        function quote($text) { return "'" . $this->db->real_escape_string($text) . "'"; }
        function setQuery($query) { $this->sql = str_replace('#__', $this->prefix, $query); return $this; }
        function execute() { ++$this->writes; return $this->db->query($this->sql); }
        function loadResult() { return $this->db->query($this->sql)->fetch_row()[0] ?? null; }
        function loadObject() {
            return $this->db->query($this->sql)->fetch_object();
        }
        function getTableColumns($name) {
            $table = str_replace('#__', $this->prefix, $name);
            return array_column($this->db->query("SHOW COLUMNS FROM $table")->fetch_all(MYSQLI_ASSOC), 'Type', 'Field');
        }
    };
    $text = file_get_contents(dirname(__DIR__) . '/admin/models/flexicontent.php');
    $start = strpos($text, 'function getItemsBadLang(');
    $methods = substr($text, $start, strpos($text, 'function getExistVersionsTable(', $start) - $start);
    $run = static function ($expected, $label) use ($driver, $methods) {
        static $i = 0;
        $name = 'IntegrityCase' . ++$i;
        eval('class ' . $name . ' { public $_db; ' . $methods . '}');
        $model = new $name;
        $model->_db = $driver;
        $driver->writes = 0;
        $actual = [$model->getItemsBadLang(), $model->getItemCountingDataOK(), $driver->writes];
        if ($expected !== $actual) throw new RuntimeException($label . ': ' . json_encode($actual));
    };
    $q = static fn($sql) => $db->query(str_replace('#__', $prefix, $sql));
    try {
        $q("CREATE TABLE #__content (id INT PRIMARY KEY, title VARCHAR(80), language VARCHAR(10), publish_down DATETIME NULL, hits INT)");
        $q("CREATE TABLE #__flexicontent_items_tmp (id INT PRIMARY KEY, title VARCHAR(80), type_id INT, lang_parent_id INT, publish_down DATETIME NULL, hits INT)");
        $q("CREATE TABLE #__flexicontent_items_ext (item_id INT PRIMARY KEY, language VARCHAR(10), type_id INT, lang_parent_id INT, KEY type_id(type_id), KEY lang_parent_id(lang_parent_id)) ENGINE=InnoDB");
        $q("CREATE TABLE #__associations (id INT, context VARCHAR(80))");
        $q("INSERT INTO #__content VALUES (1,'One','en',NULL,1),(2,'Two','en',NULL,1)");
        $q("INSERT INTO #__flexicontent_items_tmp VALUES (1,'One',3,0,NULL,10)");
        $q("INSERT INTO #__flexicontent_items_ext VALUES (1,'en',3,0)");
        $run([false,true,0], 'Clean, different hits, nullable dates, one unbound article');
        $q("INSERT INTO #__associations VALUES (3,'com_content.item'),(3,'other'),(1,'com_content.item')");
        $q("INSERT INTO #__flexicontent_items_tmp VALUES (3,'Gone',3,0,NULL,1)");
        $q("INSERT INTO #__flexicontent_items_ext VALUES (3,'',3,0)");
        $run([true,true,3], 'Orphan with missing language');
        if ($q("SELECT COUNT(*) FROM #__associations WHERE context='other' OR id=1")->fetch_row()[0] != 2) {
            throw new RuntimeException('Unrelated association removed');
        }
        $run([false,true,0], 'Repaired tables');
        $q("UPDATE #__content SET language='' WHERE id=2");
        $run([true,true,0], 'Unbound missing language');
        $q("UPDATE #__content SET language='fr'");
        $run([true,true,0], 'Mismatched language');
        $q("UPDATE #__flexicontent_items_ext SET language='fr', lang_parent_id=1");
        $run([true,false,0], 'Untransferred language parent');
        $q("UPDATE #__flexicontent_items_ext SET lang_parent_id=0, type_id=4");
        $run([false,false,0], 'Stale type');
        $q("ALTER TABLE #__flexicontent_items_ext DROP INDEX type_id");
        $run([false,false,0], 'Missing index');
        $q("ALTER TABLE #__flexicontent_items_ext ADD INDEX type_id (type_id), ENGINE=MyISAM");
        $q("UPDATE #__flexicontent_items_tmp SET type_id=4");
        $run([false,true,0], 'MyISAM');
        $q("UPDATE #__flexicontent_items_tmp SET title='Out of date'");
        $run([false,false,0], 'Stale title');
        $q("DELETE FROM #__flexicontent_items_tmp");
        $run([false,false,0], 'Missing cache row');
        echo "Post-install integrity and repair checks passed\n";
    } finally {
        $q('DROP TABLE IF EXISTS #__content, #__flexicontent_items_tmp, #__flexicontent_items_ext, #__associations');
    }
}
