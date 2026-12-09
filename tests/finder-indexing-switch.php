<?php
/**
 * FLEXIcontent updates the Smart Search index only when Joomla's "Content - Smart Search" plugin is enabled.
 * Run the real helper and the real callers (batch, list access, category and type state, association writes, Joomla's
 * own batch tasks) with the plugin disabled and enabled, and make sure that no other code triggers the Smart Search plugins.
 */
namespace Joomla\CMS\Plugin {
    final class PluginHelper {
        public static $contentFinder = false;
        public static function isEnabled($type, $plugin = null) { return $type === 'content' && $plugin === 'finder' && self::$contentFinder; }
        public static function importPlugin($type) { \FinderSwitchLog::$calls[] = 'import ' . $type; return true; }
        public static function getPlugin($type, $plugin = null) { return (object) array('params' => '{}'); }
    }
}
namespace Joomla\CMS {
    final class Factory {
        public static $app;
        public static $container;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return self::$container; }
    }
}
namespace Joomla\Database {
    interface DatabaseInterface {}
}
namespace Joomla\Event {
    interface EventInterface {}
}
namespace Joomla\Registry {
    class Registry {
        public function __construct($data = null) {}
        public function get($name, $default = null) { return $default; }
    }
}
namespace Joomla\CMS\Event\Finder {
    // Joomla 5 and later have typed events. Only the after save one is declared, to run both ways of passing arguments
    class AfterSaveEvent {}
}
namespace {
    error_reporting(E_ALL);
    set_error_handler(static function ($severity, $message, $file, $line) {
        if (!(error_reporting() & $severity)) return false;
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });

    use Joomla\CMS\Factory;
    use Joomla\CMS\Plugin\PluginHelper;

    define('_JEXEC', 1);

    final class FinderSwitchLog { public static $calls = array(); }

    // The application: records the events, and hands out Joomla's article table
    final class FinderSwitchApp {
        public function triggerEvent($name, $args = array()) {
            $keys = array_keys($args);
            FinderSwitchLog::$calls[] = 'event ' . $name . ' ' . (is_int($keys[0]) ? 'positional' : implode(',', $keys))
                . ' ' . json_encode(array_map(static function ($v) { return is_object($v) ? 'record#' . $v->id : $v; }, array_values($args)));
            return array();
        }
        public function getDispatcher() { return $this; }
        public function dispatch($name, $event) { FinderSwitchLog::$calls[] = 'dispatch ' . $name; }
        public function bootComponent($name) { FinderSwitchLog::$calls[] = 'boot ' . $name; return $this; }
        public function getMVCFactory() { return $this; }
        public function createTable($name, $prefix) { return new FinderSwitchRecord; }
    }
    final class FinderSwitchRecord {
        public $id = 0, $access = 1, $parent_id = 0, $published = 1;
        public $tableName = '#__content';
        public function load($id) { $this->id = (int) $id; return true; }
        public function getTableName() { return $this->tableName; }
    }

    // The database: every query is recorded, and has no rows
    final class FinderSwitchDb implements \Joomla\Database\DatabaseInterface {
        public function getQuery($new = false) { return new FinderSwitchQuery; }
        public function setQuery($query) { FinderSwitchLog::$calls[] = 'query ' . (is_string($query) ? substr($query, 0, 40) : $query->text); return $this; }
        public function loadObjectList() { return array(); }
        public function loadObject() { return (object) array('parent_id' => 1, 'access' => 1, 'published' => 1); }
        public function execute() { return true; }
        public function quote($text) { return "'" . $text . "'"; }
    }
    final class FinderSwitchQuery {
        public $text = '';
        public function __call($name, $args) { $this->text .= $name . ' ' . (is_string($args[0] ?? null) ? substr($args[0], 0, 30) : '') . ' '; return $this; }
    }
    final class FinderSwitchContainer { public function get($id) { return new FinderSwitchDb; } }
    final class FinderSwitchEvent implements \Joomla\Event\EventInterface {
        private $args;
        public function __construct(array $args) { $this->args = $args; }
        public function getArgument($name) { return $this->args[$name] ?? null; }
    }

    Factory::$app = new FinderSwitchApp;
    Factory::$container = new FinderSwitchContainer;

    require_once __DIR__ . '/../admin/helpers/findervisibility.php';

    $methodSource = static function ($file, $name) {
        $source = file_get_contents(__DIR__ . '/../' . $file);
        if (!preg_match('/function ' . preg_quote($name, '/') . '\(/', $source, $m, PREG_OFFSET_CAPTURE)) throw new \RuntimeException($file . ': method ' . $name . ' is missing');
        $method = ''; $depth = 0; $opened = false;
        foreach (token_get_all('<?php ' . substr($source, $m[0][1])) as $token) {
            if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
            $method .= is_array($token) ? $token[1] : $token;
            if ($token === '{' || (is_array($token) && in_array($token[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) { $depth++; $opened = true; }
            if ($token === '}' && --$depth === 0 && $opened) break;
        }
        // The helper is loaded above from the repository, the installed path does not exist here
        return str_replace("require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/findervisibility.php';", '', $method);
    };

    $run = static function ($enabled, callable $action) {
        PluginHelper::$contentFinder = $enabled;
        FinderSwitchLog::$calls = array();
        $action();
        return FinderSwitchLog::$calls;
    };
    $check = static function ($condition, $message) { if (!$condition) throw new \RuntimeException($message . "\n" . implode("\n", FinderSwitchLog::$calls)); };
    $record = static function ($id, $table = '#__content') { $r = new FinderSwitchRecord; $r->id = $id; $r->tableName = $table; return $r; };

    /**
     * The callers. Every one is the real method, run in a small class that has what the method uses
     */
    eval('class FinderSwitchListModel { public ' . $methodSource('admin/models/base/baselist.php', '_triggerFinderSaveEvent') . ' }');
    eval('class FinderSwitchCatParent { public function changestate($cid, $state = 1) { return count($cid); } }
        class FinderSwitchCategories extends FinderSwitchCatParent { public ' . $methodSource('admin/models/categories.php', 'changestate') . ' }
        class FinderSwitchTypes extends FinderSwitchCatParent { public ' . $methodSource('admin/models/types.php', 'changestate') . ' }');
    eval('class FinderSwitchTypeParent { protected function _afterStore($record, & $data) {} }
        class FinderSwitchType extends FinderSwitchTypeParent { public ' . $methodSource('admin/models/type.php', '_afterStore') . ' }');
    eval('class FinderSwitchDbHelper { public static ' . $methodSource('site/classes/helpers/db.php', 'reindexAssociatedArticle') . ' }');
    eval('use Joomla\CMS\Factory; class FinderSwitchSystemPlugin { public $batchArticleTable; public $categoryBeforeStore = array(); public '
        . $methodSource('plugins/system/flexisystem/flexisystem.php', 'onTableAfterStore') . ' }');

    $category = $record(9, '#__categories');
    $article  = $record(42);
    $actions = array(
        'list access change (before save)' => array(
            static function () use ($record) { (new FinderSwitchListModel)->_triggerFinderSaveEvent('onFinderBeforeSave', 'com_flexicontent.type', $record(7)); },
            array('import finder', 'event onFinderBeforeSave positional ["com_flexicontent.type","record#7",false]'),
        ),
        'list access change and batch update (after save)' => array(
            static function () use ($record) { (new FinderSwitchListModel)->_triggerFinderSaveEvent('onFinderAfterSave', 'com_content.article', $record(42)); },
            array('import finder', 'event onFinderAfterSave context,subject,isNew ["com_content.article","record#42",false]'),
        ),
        'batch copy (a new record)' => array(
            static function () use ($record) { (new FinderSwitchListModel)->_triggerFinderSaveEvent('onFinderAfterSave', 'com_content.article', $record(50), true); },
            array('import finder', 'event onFinderAfterSave context,subject,isNew ["com_content.article","record#50",true]'),
        ),
        'category publish / unpublish' => array(
            static function () { (new FinderSwitchCategories)->changestate(array(9, 10), 0); },
            array('import finder', 'event onFinderCategoryChangeState positional ["com_content",[9,10],0]'),
        ),
        'association category write' => array(
            static function () { FinderSwitchDbHelper::reindexAssociatedArticle(42); },
            array('boot com_content', 'import finder', 'event onFinderAfterSave positional ["com_content.article","record#42",false]'),
        ),
        'Joomla batch: category moved' => array(
            static function () use ($category) {
                $plugin = new FinderSwitchSystemPlugin;
                $plugin->categoryBeforeStore[9] = (object) array('parent_id' => 1, 'access' => 1, 'published' => 0);
                $plugin->onTableAfterStore(new FinderSwitchEvent(array('subject' => $category, 'result' => true)));
            },
            array('import finder', 'event onFinderAfterSave positional ["com_categories.category","record#9",false]'),
        ),
        'Joomla batch: article access or language' => array(
            static function () use ($article) {
                $plugin = new FinderSwitchSystemPlugin;
                $plugin->batchArticleTable = $article;
                $plugin->onTableAfterStore(new FinderSwitchEvent(array('subject' => $article, 'result' => true)));
            },
            array('import finder', 'event onFinderAfterSave positional ["com_content.article","record#42",false]'),
        ),
    );

    foreach ($actions as $name => list($action, $expected))
    {
        // FLEXIcontent's own tables are still written when the plugin is disabled, only the Smart Search part is left out
        $own = static function (array $calls) { return array_values(array_filter($calls, static function ($c) { return strpos($c, 'query UPDATE #__flexicontent_items') !== 0; })); };

        $check($own($run(false, $action)) === array(), $name . ': with the plugin disabled, the Smart Search plugins must not be loaded or called');
        $check($own($run(true, $action)) === $expected, $name . ': with the plugin enabled, the Smart Search plugins must be told');
    }

    // A batch copy stores the new item without the content events of the item form: it tells Smart Search itself, as a new
    // record, when the copy is complete
    $check(
        preg_match('/_triggerFinderSaveEvent\(\'onFinderAfterSave\', \'com_content\.article\', \$row, true\);\s*\$this->copiedIds\[\] = /', $methodSource('admin/models/items.php', 'copyitems')) === 1,
        'A batch copy must be passed to Smart Search as a new record, after its fields, categories and tags are stored'
    );

    // The type list and the type form write the links of the type's items directly: the same switch
    $typeActions = array(
        'type publish / unpublish' => static function () { (new FinderSwitchTypes)->changestate(array(3), 0); },
        'type form save' => static function () use ($record) { $data = array('id' => 3); (new FinderSwitchType)->_afterStore($record(3), $data); },
    );
    foreach ($typeActions as $name => $action)
    {
        $check($run(false, $action) === array(), $name . ': with the plugin disabled, the index must not be written');
        $calls = $run(true, $action);
        $check(count($calls) === 1 && strpos($calls[0], 'query select') === 0, $name . ': with the plugin enabled, the links of the items of the type are refreshed');
    }

    /**
     * The helper itself
     */
    PluginHelper::$contentFinder = false;
    $check(FlexicontentFinderVisibility::indexingEnabled() === false, 'The plugin is disabled: indexing must be reported as off');
    $calls = $run(false, static function () use ($check) {
        $check(FlexicontentFinderVisibility::notify('onFinderAfterSave', array('com_content.article', (object) array('id' => 5), false)) === false, 'notify() must report that nothing was sent');
    });
    $check($calls === array(), 'Plugin disabled: the Smart Search plugins must not be loaded or called');

    $calls = $run(true, static function () use ($check) {
        $check(FlexicontentFinderVisibility::indexingEnabled() === true, 'The plugin is enabled: indexing must be reported as on');
        $check(FlexicontentFinderVisibility::notify('onFinderAfterSave', array('com_content.article', (object) array('id' => 5), false)) === true, 'notify() must report that the event was sent');
    });
    $check($calls === array('import finder', 'event onFinderAfterSave positional ["com_content.article","record#5",false]'), 'Plugin enabled: the Smart Search plugins are loaded, then called');

    /**
     * Nothing else may load the Smart Search plugins or send them an event: it would index with the plugin disabled
     */
    $root  = dirname(__DIR__);
    $found = array();
    foreach (array('admin', 'site', 'plugins/system', 'plugins/content', 'plugins/flexicontent', 'plugins/flexicontent_fields', 'modules') as $dir)
    {
        if (!is_dir($root . '/' . $dir)) continue;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)) as $file)
        {
            if ($file->getExtension() !== 'php') continue;
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if ($path === 'admin/helpers/findervisibility.php') continue;
            $code = file_get_contents($file->getPathname());
            if (strpos($code, 'inder') === false) continue;
            if (preg_match('/importPlugin\(\s*[\'"]finder[\'"]|(?:triggerEvent|trigger|dispatch)\(\s*[\'"]onFinder/', $code)) $found[] = $path;
        }
    }
    $check($found === array(), 'Smart Search plugins are loaded or called outside FlexicontentFinderVisibility::notify(): ' . implode(', ', $found));

    restore_error_handler();
    echo "PASS: the Smart Search index is updated only when the Content - Smart Search plugin is enabled\n";
}
