<?php
/**
 * A Smart Search plugin that fails must not turn a stored FLEXIcontent change into an error page: run the real helper
 * with a plugin that fails while it is loaded and one that throws in its event handler. Errors of FLEXIcontent's own code
 * are not caught.
 */
namespace Joomla\CMS\Plugin {
    final class PluginHelper {
        public static $contentFinder = true;
        public static $failOnLoad = null;
        public static function isEnabled($type, $plugin = null) { return self::$contentFinder; }
        public static function importPlugin($type) {
            \FinderFailureLog::$calls[] = 'import ' . $type;
            if (self::$failOnLoad) throw self::$failOnLoad;
            return true;
        }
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
namespace Joomla\CMS\Log {
    final class Log {
        const ALL = 30719;
        const ERROR = 8;
        public static $fail = false;
        public static function addLogger(array $options, $priorities = self::ALL, $categories = array()) { \FinderFailureLog::$calls[] = 'logger ' . $options['text_file'] . ' ' . implode(',', $categories); }
        public static function add($entry, $priority = 64, $category = '') {
            if (self::$fail) throw new \RuntimeException('The log folder is not writable');
            \FinderFailureLog::$calls[] = 'log ' . $priority . ' ' . $category . ' ' . $entry;
        }
    }
}
namespace Joomla\CMS\Language {
    final class Text {
        public static function sprintf($key, ...$args) { return $key . '(' . implode('|', $args) . ')'; }
    }
}
namespace Joomla\Database {
    interface DatabaseInterface {}
}
namespace Joomla\Registry {
    class Registry {
        public function __construct($data = null) {}
        public function get($name, $default = null) { return $default; }
    }
}
namespace {
    error_reporting(E_ALL);
    set_error_handler(static function ($severity, $message, $file, $line) {
        if (!(error_reporting() & $severity)) return false;
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });

    use Joomla\CMS\Factory;
    use Joomla\CMS\Log\Log;
    use Joomla\CMS\Plugin\PluginHelper;

    define('_JEXEC', 1);
    define('JPATH_ADMINISTRATOR', __DIR__ . '/administrator');

    final class FinderFailureLog { public static $calls = array(); }

    final class FinderFailureApp {
        public $client = 'administrator';
        public $failInHandler = null;
        public function isClient($name) { return $name === $this->client; }
        public function getLanguage() { return $this; }
        public function load($extension, $path) { FinderFailureLog::$calls[] = 'language ' . $extension; return true; }
        public function enqueueMessage($message, $type) { FinderFailureLog::$calls[] = 'message ' . $type . ' ' . $message; }
        public function triggerEvent($name, $args = array()) {
            FinderFailureLog::$calls[] = 'event ' . $name;
            if ($this->failInHandler) throw $this->failInHandler;
            return array();
        }
    }
    final class FinderFailureDb implements \Joomla\Database\DatabaseInterface {
        public function getQuery($new = false) { throw new \RuntimeException('FLEXIcontent own query failed'); }
    }
    final class FinderFailureContainer { public function get($id) { return new FinderFailureDb; } }

    $app = Factory::$app = new FinderFailureApp;
    Factory::$container = new FinderFailureContainer;

    require_once __DIR__ . '/../admin/helpers/findervisibility.php';

    $check = static function ($condition, $message) { if (!$condition) throw new \RuntimeException($message . "\n" . implode("\n", FinderFailureLog::$calls)); };
    $notify = static function () {
        FinderFailureLog::$calls = array();
        try
        {
            $sent = FlexicontentFinderVisibility::notify('onFinderCategoryChangeState', array('com_content', array(9), 0));
        }
        catch (\Throwable $e)
        {
            throw new \RuntimeException('A failing Smart Search plugin reached the caller: ' . get_class($e) . ': ' . $e->getMessage());
        }
        return $sent;
    };
    $count = static function ($prefix) { return count(array_filter(FinderFailureLog::$calls, static function ($c) use ($prefix) { return strpos($c, $prefix) === 0; })); };

    // A plugin that fails while its file is loaded, as an outdated plugin does that requires a file Joomla no longer has.
    // On the site and in Web Services: logged, no message for the visitor
    PluginHelper::$failOnLoad = new \Error("Failed opening required 'administrator/components/com_finder/helpers/indexer/adapter.php'");
    $app->client = 'site';
    $check($notify() === false, 'notify() must report that the index was not updated');
    $check($count('event ') === 0, 'The event can not be sent when the plugins did not load');
    $check($count('logger flexicontent.finder_errors.php com_flexicontent.finder') === 1 && $count('log 8 com_flexicontent.finder ') === 1, 'The failure must be logged to flexicontent.finder_errors.php');
    $check(strpos(implode("\n", FinderFailureLog::$calls), "onFinderCategoryChangeState: Error: Failed opening required") !== false, 'The log entry names the event, the class and the message of the failure');
    $check($count('message ') === 0, 'A site visitor gets no message about Smart Search plugins');

    // In the back end, with a log that can not be written: still no error page, and the user is warned
    $app->client = 'administrator';
    Log::$fail = true;
    $check($notify() === false, 'notify() must report that the index was not updated');
    $check($count('message warning FLEXI_FINDER_INDEX_NOT_UPDATED(Failed opening required') === 1 && $count('language com_flexicontent') === 1, 'A back-end user must be warned that the index was not updated');
    Log::$fail = false;

    // A plugin that loads, and throws in its event handler. A batch reports every item: one warning per request, every failure logged
    PluginHelper::$failOnLoad = null;
    $app->failInHandler = new \RuntimeException('Third-party plugin failure');
    foreach (array(1, 2, 3) as $i)
    {
        $check($notify() === false, 'notify() must report that the index was not updated');
        $check($count('event onFinderCategoryChangeState') === 1 && $count('log 8 com_flexicontent.finder ') === 1, 'Every failure is logged');
        $check($count('logger ') === 0, 'The log file is set up once');
        $check($count('message ') === 0, 'The back-end user is warned once per request');
    }

    // No failure: nothing is logged, nothing is said
    $app->failInHandler = null;
    $check($notify() === true && FinderFailureLog::$calls === array('import finder', 'event onFinderCategoryChangeState'), 'Working plugins: the event is sent, without a log entry or a message');

    // Only the Smart Search plugin calls are guarded. FLEXIcontent's own index write (the links of the items of a type) and
    // a failure of the action itself still reach the caller
    $thrown = null;
    try { FlexicontentFinderVisibility::refresh('type', array(3)); } catch (\Throwable $e) { $thrown = $e->getMessage(); }
    $check($thrown === 'FLEXIcontent own query failed', 'An error of FLEXIcontent\'s own index code must not be hidden');

    $source = file_get_contents(__DIR__ . '/../admin/models/categories.php');
    $start  = strpos($source, 'public function changestate(');
    $check($start !== false, 'Category list state change is missing');
    $method = ''; $depth = 0; $opened = false;
    foreach (token_get_all('<?php ' . substr($source, $start)) as $token)
    {
        if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
        $method .= is_array($token) ? $token[1] : $token;
        if ($token === '{') { $depth++; $opened = true; }
        if ($token === '}' && --$depth === 0 && $opened) break;
    }
    eval('class FinderFailureCatParent { public $fail = false; public function changestate($cid, $state = 1) { if ($this->fail) throw new \RuntimeException("State was not written"); return count($cid); } }
        class FinderFailureCategories extends FinderFailureCatParent { '
        . str_replace("require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/findervisibility.php';", '', $method) . ' }');

    $model = new FinderFailureCategories;
    $app->failInHandler = new \RuntimeException('Third-party plugin failure');
    FinderFailureLog::$calls = array();
    $check($model->changestate(array(9, 10), 0) === 2, 'The category state change is complete: its result must be returned although a Smart Search plugin failed');
    $check($count('event onFinderCategoryChangeState') === 1, 'The Smart Search plugins were told about the category state change');

    $model->fail = true;
    $thrown = null;
    try { $model->changestate(array(9), 0); } catch (\Throwable $e) { $thrown = $e->getMessage(); }
    $check($thrown === 'State was not written', 'A failure of the state change itself must not be hidden');

    // With the Content - Smart Search plugin disabled the plugins are not loaded at all, so a broken one can not fail
    PluginHelper::$contentFinder = false;
    PluginHelper::$failOnLoad = new \Error('Failed opening required');
    $check($notify() === false && FinderFailureLog::$calls === array(), 'Plugin disabled: the Smart Search plugins must not be loaded');

    restore_error_handler();
    echo "PASS: a failing Smart Search plugin does not break a stored FLEXIcontent change\n";
}
