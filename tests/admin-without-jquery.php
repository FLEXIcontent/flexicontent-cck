<?php
/**
 * Administrator pages start without jQuery: the shared loader decides it for every page,
 * not for a list of views (the Comments managers, the permission debug pages, the dashboard tools,
 * Joomla's Plugins screen and its article form were missing from the list).
 * Runs the actual framework loader with a recording document, without Joomla or a database.
 */
namespace Joomla\Registry {
    class Registry {
        public function __construct(public array $values = []) {}
        public function get($name, $default = null) { return $this->values[$name] ?? $default; }
    }
}
namespace Joomla\CMS {
    class Factory { public static $app; public static function getApplication() { return self::$app; } }
}
namespace Joomla\CMS\Component {
    class ComponentHelper { public static $params; public static function getParams($name) { return self::$params; } }
}
namespace Joomla\CMS\Uri {
    class Uri { public static function root($path = false) { return $path ? '' : 'https://fixture.invalid/'; } public static function base($path = false) { return self::root($path); } }
}
namespace Joomla\CMS\Language {
    class Text { public static function script($key, ...$args) {} }
}
namespace Joomla\CMS\Plugin { class PluginHelper { public static function isEnabled(...$args) { return false; } } }
namespace Joomla\CMS\HTML {
    class HTMLHelper {
        public static function _($name, ...$args) {
            // jQuery is the only library Joomla's own helper would add here
            \Joomla\CMS\Factory::$app->document->events[] = $name === 'jquery.framework' ? 'jquery' : $name;
        }
    }
}
namespace {
    error_reporting(E_ALL);
    set_error_handler(static function ($level, $message, $file, $line) { throw new \ErrorException($message, 0, $level, $file, $line); });
    define('_JEXEC', 1); define('FLEXI_J40GE', true); define('FLEXI_J30GE', true); define('FLEXI_VHASH', 'test');
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
    require __DIR__ . '/../site/classes/helpers/html.php';

    $document = new class {
        public array $events = [];
        public function addScript($url, ...$args) { $this->events[] = $url; }
        public function addStyleSheet($url, ...$args) { $this->events[] = $url; }
        public function addScriptDeclaration($script) {}
        public function addStyleDeclaration($style) {}
    };
    $app = new class($document) {
        public string $client = 'administrator';
        public array $request = [];
        public function __construct(public $document) {}
        public function isClient($client) { return $client === $this->client; }
        public function getDocument() { return $this->document; }
        public function getInput() {
            $request = $this->request;
            return new class($request) {
                public function __construct(private array $request) {}
                public function getCmd($key, $default = '') { return $this->request[$key] ?? $default; }
            };
        }
        public function enqueueMessage($text, $type) { throw new \RuntimeException($text); }
    };
    \Joomla\CMS\Factory::$app = $app;
    // The component defaults: jQuery would be loaded wherever the loader still allows it
    \Joomla\CMS\Component\ComponentHelper::$params = new \Joomla\Registry\Registry(['select_lib_type' => 0, 'loadfw_jquery' => 1]);

    $pages = [
        'Comments manager'            => ['option' => 'com_flexicontent', 'view' => 'discussions'],
        'Comment form'                => ['option' => 'com_flexicontent', 'view' => 'discussion'],
        'Permissions of a user'       => ['option' => 'com_flexicontent', 'view' => 'debuguser'],
        'Permissions of a group'      => ['option' => 'com_flexicontent', 'view' => 'debuggroup'],
        'Database engine tool'        => ['option' => 'com_flexicontent', 'view' => 'flexicontent', 'layout' => 'dbengine'],
        'Version check'               => ['option' => 'com_flexicontent', 'view' => 'flexicontent', 'layout' => 'fversion'],
        'Language pack tool'          => ['option' => 'com_flexicontent', 'view' => 'flexicontent', 'layout' => 'language'],
        'Dashboard'                   => ['option' => 'com_flexicontent'],
        'Items'                       => ['option' => 'com_flexicontent', 'view' => 'items'],
        'Joomla article form'         => ['option' => 'com_content', 'view' => 'article', 'layout' => 'edit'],
        'Joomla plugin settings'      => ['option' => 'com_plugins', 'view' => 'plugin', 'layout' => 'edit'],
        'Joomla module settings'      => ['option' => 'com_modules', 'view' => 'module', 'layout' => 'edit'],
        'FLEXIcontent Options'        => ['option' => 'com_config', 'view' => 'component', 'component' => 'com_flexicontent'],
    ];
    foreach ($pages as $name => $request) {
        $app->request = $request;
        if (!flexicontent_html::usesNativeAdminAssets()) throw new \RuntimeException("$name still starts with the shared jQuery loader");
    }

    // The loader caches its decision for the request: check it on a page that was missing from the old list
    $app->request = $pages['Comments manager'];
    foreach (['jQuery', 'flexi-lib-form'] as $framework) flexicontent_html::loadFramework($framework);
    $jquery = array_filter($document->events, static fn($asset) => $asset === 'jquery' || str_contains((string) $asset, 'jquery'));
    if ($jquery) throw new \RuntimeException('The Comments manager loaded jQuery: ' . implode(', ', $jquery));
    if (!array_filter($document->events, static fn($asset) => str_ends_with((string) $asset, '/flexi-lib-form.js'))) throw new \RuntimeException('The form library was not loaded');

    // The front end is decided elsewhere (Choices.js mode and the legacy widgets)
    $app->client = 'site';
    $app->request = ['option' => 'com_flexicontent', 'view' => 'category'];
    if (flexicontent_html::usesNativeAdminAssets()) throw new \RuntimeException('The administrator rule applied to the front end');

    echo "PASS: " . count($pages) . " administrator pages start without jQuery\n";
}
