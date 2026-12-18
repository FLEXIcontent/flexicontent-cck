<?php
// Run the tag store's repair step twice in the same request, once per fixture.
namespace Joomla\CMS {
    class Factory {
        static $db;
        static function getContainer() { return self::$db; }
        static function getApplication() { return self::$db; }
    }
}
namespace {
    define('_JEXEC', 1);
    define('FLEXI_J40GE', true);
    require dirname(__DIR__) . '/site/classes/helpers/db.php';

    class TagStoreFixture {
        public $checks = 0, $updates = 0, $rebuilds = 0;
        public $query, $_db;
        public PDO $database;
        function __construct(string $mode) {
            $this->_db = $this;
            $this->database = new PDO('sqlite::memory:');
            $this->database->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, parent_id INTEGER, lft INTEGER, rgt INTEGER)');
            $this->database->exec('INSERT INTO tags VALUES (1,0,0,7),(2,1,1,6),(3,2,2,3),(4,2,4,5)');
            if ($mode === '--broken') $this->database->exec('UPDATE tags SET parent_id=0 WHERE id=3');
            if ($mode === '--bounds') $this->database->exec('UPDATE tags SET rgt=lft WHERE id=3');
            if ($mode === '--reversed') $this->database->exec('UPDATE tags SET rgt=lft-1 WHERE id=3');
        }
        function get($service) { return $this; }
        function bootComponent($component) { return $this; }
        function getMVCFactory() { return $this; }
        function createTable($name, $client) { return $this; }
        function setQuery($query) { $this->query = str_replace('#__', '', $query); return $this; }
        function loadResult() { ++$this->checks; return $this->database->query($this->query)->fetchColumn(); }
        function execute() {
            $this->updates += $this->database->exec($this->query);
            return true;
        }
        function rebuild() { ++$this->rebuilds; }
    }

    $text = file_get_contents(dirname(__DIR__) . '/admin/tables/flexicontent_tags.php');
    $marker = '$record_ext->_tbl_key = $fk_ext;';
    $start = strpos($text, $marker, strpos($text, 'public function store(')) + strlen($marker);
    $end = strpos($text, '$record_ext->$fk_ext =', $start);
    $step = eval('return function () { $record_ext = $this; ' . substr($text, $start, $end - $start) . ' };');
    $mode = $argv[1] ?? 'healthy';
    $broken = (int) ($mode !== 'healthy');
    $fixture = Joomla\CMS\Factory::$db = new TagStoreFixture($mode);
    $step->call($fixture);
    $step->call($fixture);
    if ([$fixture->checks, $fixture->updates, $fixture->rebuilds] !== [1, (int) ($mode === '--broken'), $broken]) {
        throw new RuntimeException("Expected one check and $broken repairs across two stores");
    }
    $parents = $fixture->database->query('SELECT parent_id FROM tags ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    if ($parents !== [0, 1, $mode === '--broken' ? 1 : 2, 2]) throw new RuntimeException('Incorrect parent repair');
    echo "Tag tree repair passed ($mode)\n";
}
