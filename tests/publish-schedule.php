<?php
namespace Joomla\CMS {
    class Factory {
        public static function getContainer() { return new self; }
        public function get($class) { return null; }
    }
}
namespace Joomla\CMS\Table {
    class Content {
        public static $writes = [];
        public $id, $_tbl, $_tbl_key, $publish_up;
        public function setColumnAlias(...$args) {}
        public function getError() { return 'Missing article'; }
        public function setError($message) {}
        public function load($id) {
            $this->id = $id;
            $dates = [1 => '2020-01-01', 2 => '2037-01-01', 3 => null];
            $this->publish_up = $dates[$id] ?? null;
            return array_key_exists($id, $dates);
        }
        public function publish($pks = null, $state = 1, $userId = 0) {
            foreach ($pks as $id) {
                self::$writes[$this->_tbl][$id] = $this->publish_up ?? 'now';
            }
            return true;
        }
    }
}
namespace {
    define('_JEXEC', 1);
    require dirname(__DIR__) . '/admin/tables/flexicontent_basetable_trait.php';
    class Articles extends Joomla\CMS\Table\Content {
        use flexicontent_basetable_trait;
        public $_tbl = '#__content', $_tbl_key = 'id', $_tbl_tmp = 'tmp';
        public $_tbl_key_tmp = 'id', $_frn_key_tmp = 'id';
        public $_jtbls = ['#__content' => ['Content', 'JTable', 'state'], 'tmp' => ['Content', 'JTable', 'state']];
    }
    $articles = new Articles;
    $articles->publish_up = 'previous';
    $expected = [1 => '2020-01-01', 2 => '2037-01-01', 3 => 'now'];
    if (!$articles->publish([1, 2, 3]) || $articles->publish_up !== 'previous'
        || Articles::$writes['#__content'] !== $expected || Articles::$writes['tmp'] !== $expected) {
        throw new RuntimeException('Mixed publication dates changed');
    }
    if ($articles->publish([99])) throw new RuntimeException('Missing article accepted');
}
