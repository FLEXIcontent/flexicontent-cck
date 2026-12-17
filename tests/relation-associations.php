<?php
// Separate helper instances model separate requests, with and without translations.
namespace Joomla\CMS {
    class Factory {
        static $db;
        static function getContainer() { return self::$db; }
    }
}
namespace {
    class flexicontent_html {
        static function getSiteDefaultLang() { return 'en-GB'; }
    }
    $source = file_get_contents(dirname(__DIR__) . '/site/classes/helpers/db.php');
    $start = strpos($source, 'static function getOriginalContentItemids(');
    $end = strpos($source, 'static function getLangAssocs(', $start);
    foreach ([0, 1] as $linked) {
        $class = 'RelationLanguageCase' . $linked;
        eval('class ' . $class . ' {' . substr($source, $start, $end - $start) . '}');
        $db = \Joomla\CMS\Factory::$db = new class($linked) {
            public $probes = 0, $joins = 0;
            function __construct(public $hasLinks) {}
            function get($service) { return $this; }
            function quote($s) { return "'$s'"; }
            function setQuery($q) {
                if (!str_contains($q, 'com_content.item')) throw new RuntimeException('Check only item associations');
                return $this;
            }
            function loadResult() { ++$this->probes; return $this->hasLinks; }
            function loadObjectList($key) { ++$this->joins; return [4 => (object) ['original_id'=>12]]; }
        };
        $items = [(object) ['id'=>4], (object) ['id'=>8]];
        $class::getOriginalContentItemids($items);
        $class::getOriginalContentItemids($items[0]);
        $map = $class::getOriginalContentItemids([], [4,8]);
        if ($items[0]->lang_parent_id !== ($linked ? 12 : 4) || $items[1]->lang_parent_id !== 8
            || count($map) !== $linked || $db->probes !== 1 || $db->joins !== 3 * $linked) {
            throw new RuntimeException('Translation parent or request-local lookup count changed');
        }
    }
    echo "Relation association lookups passed\n";
}
