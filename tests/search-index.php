<?php
namespace Joomla\CMS {
    class Factory {
        public static function getApplication() { return new self; }
        public function get($key) { return $key === 'dbprefix' ? 'j_' : 'db'; }
    }
}
namespace {
    define('_JEXEC', 1);
    class FlexicontentFields {
        public static function getSearchFields(...$args) { return [7 => true, 12 => true]; }
    }
    $root = dirname(__DIR__) . '/admin/';
    $src = file_get_contents($root . 'models/search.php');
    $start = strpos($src, 'public function purge(');
    $end = strpos($src, '// VERIFY all search tables exist', $start);
    eval('class SearchPurge { public $_db; ' . substr($src, $start, $end - $start) . '}}');
    $model = new SearchPurge;
    $db = $model->_db = new class {
        public $sql, $writes = [];
        public function quote($text) { return "'$text'"; }
        public function setQuery($sql) { $this->sql = $sql; return $this; }
        public function execute() { $this->writes[] = $this->sql; }
        public function loadColumn() { return ['j_flexicontent_advsearch_index_field_7', 'j_flexicontent_advsearch_index_field_12']; }
    };
    $model->purge([]);
    if ($db->writes) throw new RuntimeException('Empty quick purge changed the index');
    $model->purge([12]);
    if (count($db->writes) !== 2 || !str_ends_with($db->writes[1], '_12')) throw new RuntimeException('Wrong field purged');
    $db->writes = [];
    $model->purge(null);
    if (count($db->writes) !== 3) throw new RuntimeException('Incomplete full purge');

    $src = file_get_contents($root . 'controllers/search.raw.php');
    $start = strpos($src, '$record_ids = $records_model->getFieldsItems');
    $end = strpos($src, '// Set record ids into session', $start);
    $finish = strpos($src, 'private function finishIndex');
    $helper = $finish === false ? '' : substr($src, $finish, strpos($src, "\n\t}", $finish) + 3 - $finish);
    eval('class Counter {
        private static $record_limit = 1000;
        public function getFieldsItems($ids, &$total, ...$args) { $total = 0; return []; }
        public function countEmpty($db, $indexer) {
            $records_model = $this;
            $fields = [];
            ' . substr($src, $start, $end - $start) . '
        }' . $helper . '}');
    foreach (['basic' => 'issearch', 'advanced' => 'isadvsearch'] as $indexer => $column) {
        $db->writes = [];
        (new Counter)->countEmpty($db, $indexer);
        if (!str_contains($db->writes[0] ?? '', "CASE $column")) throw new RuntimeException("Unfinished $indexer job");
    }
}
