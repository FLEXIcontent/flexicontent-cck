<?php
namespace Joomla\Event { interface EventInterface {} }
namespace {
    class Factory {
        public static $updates = [];
        public static function getContainer() { return new self; }
        public function get($id) { return $this; }
        public function setQuery($sql) { self::$updates[] = $sql; return $this; }
        public function execute() {}
    }
    class FlexicontentFinderVisibility { public static function notify(...$args) {} }
    $src = file_get_contents(dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php');
    $methods = '';
    foreach (['onTableAfterStore', 'onTableAfterReorder'] as $method) {
        $start = strpos($src, 'public function ' . $method . '(');
        if ($start !== false) $methods .= substr($src, $start, strpos($src, "\n\t}", $start) + 3 - $start);
    }
    eval('class SyncPlugin {
        public $batchArticleTable;
        public function _isInternalEvent() { return false; }
        ' . $methods . '}');
    $event = new class implements Joomla\Event\EventInterface {
        public $id = 5, $catid = 9;
        public function getArgument($key) { return $key === 'subject' ? $this : true; }
        public function getTableName() { return '#__content'; }
    };
    $plugin = new SyncPlugin;
    $plugin->batchArticleTable = $event;
    $plugin->onTableAfterStore($event);
    $batch = Factory::$updates[0];
    if (!str_contains($batch, 't.modified_by = c.modified_by') || !str_contains($batch, 't.modified = c.modified')
        || !str_contains($batch, 'WHERE t.id = 5')) throw new RuntimeException('Batch modification details missing');
    $plugin->onTableAfterReorder($event);
    $sql = end(Factory::$updates);
    foreach (['t.ordering = c.ordering', 't.modified_by = c.modified_by', 'WHERE c.catid = 9', 't.modified_by <=> c.modified_by'] as $part) {
        if (!str_contains($sql, $part)) throw new RuntimeException("Missing reorder clause: $part");
    }
}
