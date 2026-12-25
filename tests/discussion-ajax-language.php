<?php
/**
 * The AJAX answers of the 'discussion' field are in the language of the page: its address has no language,
 * so Joomla would answer in the default language of the site. Runs the real plugin method with doubles of Joomla.
 *
 *   php tests/discussion-ajax-language.php
 */
namespace Joomla\CMS {
    final class Factory {
        public static $app, $language, $factory;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($service) { return Factory::$factory; } }; }
    }
}
namespace Joomla\CMS\Language {
    interface LanguageFactoryInterface {}
    final class Text { public static function _($key) { return $key; } }
    final class LanguageHelper {
        public static $installed = array('en-GB', 'ru-RU', 'uk-UA');
        public static function getContentLanguages($a, $b, $c) {
            return array('ru-RU' => (object) array('published' => 1), 'uk-UA' => (object) array('published' => 1), 'de-DE' => (object) array('published' => 1));
        }
        public static function exists($tag, $path) { return in_array($tag, self::$installed, true); }
    }
}
namespace Joomla\CMS\Session { final class Session {} }
namespace Joomla\CMS\Uri { final class Uri {} }
namespace {
    use Joomla\CMS\Factory;

    define('_JEXEC', 1);
    define('JPATH_ROOT', dirname(__DIR__));
    define('JPATH_SITE', '/site');
    define('JPATH_ADMINISTRATOR', JPATH_ROOT . '/admin-does-not-exist');

    $checks = 0; $failures = array();
    function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }

    final class LanguageDouble {
        public $tag, $debug, $loads = array();
        public function __construct($tag, $debug = false) { $this->tag = $tag; $this->debug = $debug; }
        public function getTag() { return $this->tag; }
        public function load($extension, $path = '', $tag = null, $reload = false) { $this->loads[] = $extension . '|' . $path . '|' . ($tag ?? ''); return true; }
    }
    final class LanguageFactoryDouble implements Joomla\CMS\Language\LanguageFactoryInterface {
        public function createLanguage($tag, $debug = false) { return new LanguageDouble($tag, $debug); }
    }
    final class AppDouble {
        public $language;
        public function __construct($tag) { $this->language = new LanguageDouble($tag); }
        public function getLanguage() { return $this->language; }
        public function loadLanguage($language) { $this->language = $language; }
        public function get($key, $default = null) { return $key === 'debug_lang' ? 0 : $default; }
    }

    // The parent class of the fields is not needed by the method
    class FCField { public function __construct(&$subject, $params) {} }

    // The translations helper (the list of the content languages) is loaded by the method from the administrator folder
    require JPATH_ROOT . '/admin/helpers/discussion/translations.php';
    eval('?>' . str_replace("require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/discussion/translations.php';", '',
        file_get_contents(JPATH_ROOT . '/plugins/flexicontent_fields/discussion/discussion.php')));

    Factory::$factory = new LanguageFactoryDouble;

    // A page in Ukrainian, Joomla answers in Russian (the default language)
    Factory::$app = new AppDouble('ru-RU');
    Factory::$language = Factory::$app->language;

    check(plgFlexicontent_fieldsDiscussion::useLanguage('uk-UA') === true, 'the language of the page is used');
    check(Factory::$app->getLanguage()->getTag() === 'uk-UA', 'the application answers in the language of the page');
    check(Factory::$language === Factory::$app->getLanguage(), 'the texts (Text::_) use the same language');

    $loads = Factory::$app->getLanguage()->loads;
    check(in_array('joomla|/site|', $loads, true), 'the texts of Joomla are loaded (dates)');
    check(in_array('com_flexicontent|/site|', $loads, true), 'the texts of the component are loaded');
    $en = array_search('plg_flexicontent_fields_discussion|' . JPATH_ADMINISTRATOR . '|en-GB', $loads, true);
    $uk = array_search('plg_flexicontent_fields_discussion|' . JPATH_ADMINISTRATOR . '|uk-UA', $loads, true);
    check($en !== false && $uk !== false && $en < $uk, 'the texts of the field: English first, then the language of the page');

    // Nothing changes: same language, no language, unknown language, language without installed language pack
    foreach (array('uk-UA' => 'the same language', '' => 'no language', 'xx-XX' => 'not a content language', 'de-DE' => 'no language pack') as $tag => $label)
    {
        $before = Factory::$app->getLanguage();
        check(plgFlexicontent_fieldsDiscussion::useLanguage($tag) === false && Factory::$app->getLanguage() === $before, "the language is kept: $label");
    }

    // Every AJAX method of the field must be callable: call_extfunc refuses the methods not in task_callable
    $plugin   = new ReflectionClass('plgFlexicontent_fieldsDiscussion');
    $callable = $plugin->getProperty('task_callable')->getDefaultValue();
    foreach ($plugin->getMethods(ReflectionMethod::IS_PUBLIC) as $method)
    {
        if (preg_match('/^dc[A-Z]/', $method->name))
        {
            check(in_array($method->name, $callable, true), 'the AJAX method ' . $method->name . ' can be called (task_callable)');
        }
    }
    check(in_array('dcReact', $callable, true), 'the reactions can be called');

    // The AJAX address has no 'index.php': a site that redirects it to '/' would turn the POST requests into GET
    $source = file_get_contents(JPATH_ROOT . '/plugins/flexicontent_fields/discussion/discussion.php');
    check(strpos($source, "Uri::root(true) . '/?option=com_flexicontent&task=call_extfunc") !== false, 'the AJAX address is the root of the site, without index.php');
    check(strpos($source, "/index.php?option=com_flexicontent&task=call_extfunc") === false, 'no AJAX address with index.php');

    // A refused token (page from a cache) answers with the token of the session, the script sends the request again
    check(preg_match("~hasFormToken\\(\\\$input\\)\\)\\s*\\{\\s*(//[^\\n]*\\s*)*\\\$this->respond\\(array\\('error' => Text::_\\('FLEXI_DC_ERR_TOKEN'\\), 'token' => Session::getFormToken\\(\\)\\)\\);~", $source) === 1, 'a refused token answers with the token of the session');
    $js = file_get_contents(JPATH_ROOT . '/plugins/flexicontent_fields/discussion/js/discussion.js');
    check(strpos($js, 'data.error && data.token && post && !retried') !== false, 'the script sends the request again with the new token, once');

    echo $failures ? "FAILED:\n - " . implode("\n - ", $failures) . "\n" : '';
    echo "$checks checks " . ($failures ? count($failures) . ' failed' : 'passed') . "\n";
    exit($failures ? 1 : 0);
}
