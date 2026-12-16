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
        function __construct(public int $broken) { $this->_db = $this; }
        function get($service) { return $this; }
        function bootComponent($component) { return $this; }
        function getMVCFactory() { return $this; }
        function createTable($name, $client) { return $this; }
        function setQuery($query) { $this->query = $query; return $this; }
        function loadResult() { ++$this->checks; return $this->broken; }
        function execute() {
            if (str_starts_with($this->query, 'UPDATE')) ++$this->updates;
            return true;
        }
        function rebuild() { ++$this->rebuilds; }
    }

    $text = file_get_contents(dirname(__DIR__) . '/admin/tables/flexicontent_tags.php');
    $marker = '$record_ext->_tbl_key = $fk_ext;';
    $start = strpos($text, $marker, strpos($text, 'public function store(')) + strlen($marker);
    $end = strpos($text, '$record_ext->$fk_ext =', $start);
    $step = eval('return function () { $record_ext = $this; ' . substr($text, $start, $end - $start) . ' };');
    $broken = (int) in_array('--broken', $argv, true);
    $fixture = Joomla\CMS\Factory::$db = new TagStoreFixture($broken);
    $step->call($fixture);
    $step->call($fixture);
    if ([$fixture->checks, $fixture->updates, $fixture->rebuilds] !== [1, $broken, $broken]) {
        throw new RuntimeException("Expected one check and $broken repairs across two stores");
    }
    echo "Tag tree repair passed (broken = $broken)\n";
}
