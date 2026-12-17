<?php
// Run the template scanner against real files with a small in-memory callback cache.
namespace Joomla\CMS\Component {
    class ComponentHelper {
        public static function getParams($component) { return new self; }
        public function get($key) { return false; }
    }
}
namespace Joomla\CMS {
    class Factory {
        public static $cache;
        public static function getContainer() { return new self; }
        public function get($service) { return $this; }
        public function createCacheController($type, $options) { return self::$cache; }
    }
    class TestCache {
        public $cleans = 0;
        private $data;
        public function setCaching($enabled) {}
        public function setLifeTime($minutes) {}
        public function gc() {}
        public function clean() { $this->data = null; $this->cleans++; }
        public function get($callback, $args) {
            $this->data ??= serialize(call_user_func_array($callback, $args));
            return unserialize($this->data);
        }
    }
}
namespace Joomla\Filesystem {
    class Folder {
        public static function folders($root) {
            return array_map('basename', glob($root . '/*', GLOB_ONLYDIR));
        }
    }
    class Path {
        public static function clean($path) { return $path; }
    }
}
namespace {
    use Joomla\CMS\Factory;

    if (PHP_SAPI !== 'cli') exit;
    define('_JEXEC', 1);
    define('DS', DIRECTORY_SEPARATOR);
    define('JDEBUG', false);
    define('FLEXI_CACHE_TIME', 60);
    define('JPATH_ROOT', sys_get_temp_dir() . '/fc-layout-' . bin2hex(random_bytes(6)));
    require __DIR__ . '/../site/classes/helpers/tmpl.php';

    $cache = Factory::$cache = new \Joomla\CMS\TestCache;
    $root = JPATH_ROOT . '/components/com_flexicontent/templates';
    $xml = '<template><author>Test</author></template>';
    mkdir($root . '/article', 0700, true);
    mkdir($root . '/shared');
    try {
        file_put_contents($root . '/article/item.xml', $xml);
        file_put_contents($root . '/shared/helper.php', '<?php');
        for ($i = 0; $i < 3; $i++) {
            $layouts = flexicontent_tmpl::parseTemplates();
            if (!isset($layouts->items->article) || isset($layouts->items->shared) || isset($layouts->category->shared)) {
                throw new RuntimeException('Unexpected layout list');
            }
        }
        if ($cache->cleans !== 0) throw new RuntimeException('Shared folder caused ' . $cache->cleans . ' cache clears');

        foreach (['item' => 'items', 'category' => 'category'] as $view => $group) {
            $before = $cache->cleans;
            $file = $root . '/shared/' . $view . '.xml';
            file_put_contents($file, $xml);
            $layouts = flexicontent_tmpl::parseTemplates();
            if (!isset($layouts->{$group}->shared)) throw new RuntimeException("Missing new $view layout");
            flexicontent_tmpl::parseTemplates();
            if ($cache->cleans !== $before + 1) throw new RuntimeException("Unexpected cache clears for $view");

            file_put_contents($file, str_replace('Test', 'Updated', $xml));
            touch($file, time() + 5);
            clearstatcache();
            $layouts = flexicontent_tmpl::parseTemplates('', false, ['shared']);
            if ($layouts->{$group}->shared->author !== 'Updated') throw new RuntimeException("Missed $view edit");

            unlink($file);
            $layouts = flexicontent_tmpl::parseTemplates('', true);
            if (isset($layouts->{$group}->shared)) throw new RuntimeException("Stale $view layout");
        }
        echo "Shared folder, item and category layout checks passed\n";
    } finally {
        foreach (['article/item.xml', 'shared/helper.php', 'shared/item.xml', 'shared/category.xml'] as $file) {
            if (is_file($root . '/' . $file)) unlink($root . '/' . $file);
        }
        rmdir($root . '/article');
        rmdir($root . '/shared');
        rmdir($root);
        rmdir(dirname($root));
        rmdir(dirname($root, 2));
        rmdir(JPATH_ROOT);
    }
}
