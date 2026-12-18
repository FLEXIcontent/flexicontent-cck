<?php
namespace Joomla\Event { interface EventInterface {} }
namespace Joomla\CMS {
    class Factory {
        public static $reads = 0;
        public static $visible = true;
        public static function getContainer() { return new self; }
        public function get($id) { return $this; }
        public function quote($s) { return "'$s'"; }
        public function setQuery($sql) { return $this; }
        public function loadObjectList() {
            ++self::$reads;
            return self::$visible ? [
                (object) ['id' => 4, 'parent_id' => 1, 'title' => 'Root', 'description' => ''],
                (object) ['id' => 5, 'parent_id' => 4, 'title' => 'Child', 'description' => '']
            ] : [];
        }
    }
}
namespace {
    use Joomla\CMS\Factory;
    define('FLEXI_J16GE', true);
    define('FLEXI_CAT_EXTENSION', 'com_content');
    $source = file_get_contents(dirname(__DIR__) . '/site/classes/flexicontent.categories.php');
    eval(substr($source, strpos($source, 'class flexicontent_cats')));
    $source = file_get_contents(dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php');
    $events = ['onTableAfterStore', 'onTableAfterReorder', 'onTableAfterDelete', 'onCategoryChangeState', 'onContentChangeState'];
    $methods = '';
    foreach ($events as $name) {
        $at = strpos($source, 'public function ' . $name . '(');
        if ($at !== false) $methods .= substr($source, $at, strpos($source, "\n\t}", $at) + 3 - $at);
    }
    eval('class Plugin { public $batchArticleTable; public function _isInternalEvent() { return false; } ' . $methods . '}');
    $plugin = new Plugin;
    $event = new class implements Joomla\Event\EventInterface {
        public $id = 4;
        public function getArgument($key) { return $key === 'subject' ? $this : true; }
        public function getTableName() { return '#__categories'; }
    };
    foreach ([0, 1] as $depth) {
        $first = flexicontent_cats::getCategoriesTree(true, 0, $depth);
        $first[4]->childrenarray[0]->title = 'Modified';
        $second = flexicontent_cats::getCategoriesTree(true, 0, $depth);
        if ($second[4]->childrenarray[0]->title !== 'Child' || (!$depth && $second[4]->childrenarray[0] !== $second[5])) {
            throw new RuntimeException('Child objects leaked between selectors or lost their link within a selector');
        }
    }
    if (Factory::$reads !== 2) throw new RuntimeException('Expected one query per depth');
    foreach ($events as $name) {
        flexicontent_cats::resetTreeCache();
        Factory::$visible = true;
        flexicontent_cats::getCategoriesTree(true);
        Factory::$visible = false;
        if ($name === 'onContentChangeState') $plugin->$name('com_content.category', [4], 0);
        else $plugin->$name($event);
        if (flexicontent_cats::getCategoriesTree(true)) throw new RuntimeException("Stale category after $name");
    }
    echo "Category tree isolation, depth, query count and invalidation passed\n";
}
