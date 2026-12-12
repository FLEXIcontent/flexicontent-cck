<?php
/**
 * Component option 'defer_frontend_assets': the real helpers and the real loader of GLightbox are run with a
 * recording document, without Joomla or a database. With the option off, and in the backend, the calls made to
 * Joomla must be the ones made before the option existed.
 *
 * Run: php tests/defer-frontend-assets.php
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
    class Uri { public static function root($path = false) { return $path ? '/sub' : 'https://fixture.invalid/sub/'; } public static function base($path = false) { return self::root($path); } }
}
namespace Joomla\CMS\Language {
    class Text { public static function script($key, ...$args) {} }
}
namespace Joomla\CMS\Plugin { class PluginHelper { public static function isEnabled(...$args) { return false; } } }
namespace {
    error_reporting(E_ALL);
    set_error_handler(static function ($level, $message, $file, $line) { throw new \ErrorException($message, 0, $level, $file, $line); });
    define('_JEXEC', 1); define('FLEXI_J40GE', true); define('FLEXI_J30GE', true); define('FLEXI_VHASH', 'hash');
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
    $root = dirname(__DIR__);
    require $root . '/site/classes/helpers/html.php';

    $failures = array(); $checks = 0;
    $check = static function ($ok, $label) use (&$failures, &$checks) { ++$checks; if (!$ok) $failures[] = $label; };

    class RecordingAssets {
        public array $calls = [];
        public function registerAndUseScript($name, $uri, $options = [], $attributes = []) { $this->calls[] = ['script', $name, $uri, $options, $attributes]; }
        public function registerAndUseStyle($name, $uri, $options = [], $attributes = []) { $this->calls[] = ['style', $name, $uri, $options, $attributes]; }
    }
    class RecordingDocument {
        public array $scripts = [], $styles = [], $tags = [];
        public RecordingAssets $assets;
        public function __construct(public string $type = 'html') { $this->assets = new RecordingAssets; }
        public function getType() { return $this->type; }
        public function addScript($url, $options = [], $attributes = []) { $this->scripts[$url] = [$options, $attributes]; }
        public function addStyleSheet($url, $options = [], $attributes = []) { $this->styles[$url] = [$options, $attributes]; }
        public function addScriptDeclaration($script) {}
        public function addCustomTag($tag) { $this->tags[] = $tag; }
        public function getWebAssetManager() { return $this->assets; }
    }

    function page($client, $option, $type = 'html') {
        $document = new RecordingDocument($type);
        \Joomla\CMS\Factory::$app = new class($document, $client) {
            public function __construct(public $document, private $client) {}
            public function isClient($client) { return $client === $this->client; }
            public function getDocument() { return $this->document; }
            public function getInput() { return new class { public function getCmd($key, $default = '') { return $default; } }; }
        };
        \Joomla\CMS\Component\ComponentHelper::$params = new \Joomla\Registry\Registry($option === null ? [] : ['defer_frontend_assets' => $option]);
        return $document;
    }

    $add = static function () {
        flexicontent_html::addDeferrableScript('/a.js', ['version' => '1']);
        flexicontent_html::addDeferrableStyle('/a.css', ['version' => '1']);
        flexicontent_html::addDeferrableScript('plugins/b.js', ['version' => '2'], 'b');
        flexicontent_html::addDeferrableStyle('plugins/b.css', ['version' => '2'], 'b');
    };

    // Nothing changes: option not saved yet, option off, backend, AJAX (raw) answers
    foreach ([
        'not configured' => ['site', null, 'html'],
        'off'            => ['site', '0', 'html'],
        'backend'        => ['administrator', '1', 'html'],
        'raw document'   => ['site', '1', 'raw'],
    ] as $case => [$client, $option, $type]) {
        $d = page($client, $option, $type);
        $add();
        $check($d->scripts === ['/a.js' => [['version' => '1'], []]], "$case: script without attributes");
        $check($d->styles === ['/a.css' => [['version' => '1'], []]], "$case: style sheet without attributes");
        $check($d->assets->calls === [
            ['script', 'b', 'plugins/b.js', ['version' => '2'], []],
            ['style', 'b', 'plugins/b.css', ['version' => '2'], []],
        ], "$case: web assets without attributes");
        $check($d->tags === [], "$case: no noscript tag");
    }

    // Frontend with the option on
    $d = page('site', '1');
    $add();
    $style = ['media' => 'print', 'onload' => "this.media='all'", 'data-fc-deferred-css' => '1'];
    $check($d->scripts['/a.js'] === [['version' => '1'], ['defer' => true]], 'on: script is deferred');
    $check($d->styles['/a.css'] === [['version' => '1'], $style], 'on: style sheet does not block');
    $check($d->assets->calls === [
        ['script', 'b', 'plugins/b.js', ['version' => '2'], ['defer' => true]],
        ['style', 'b', 'plugins/b.css', ['version' => '2'], $style],
    ], 'on: web assets get the same attributes');
    $check($d->tags === [
        '<noscript><link rel="stylesheet" href="/a.css?1"></noscript>',
        '<noscript><link rel="stylesheet" href="/sub/plugins/b.css?2"></noscript>',
    ], 'on: a plain link for pages without JavaScript');
    $fallback = '/sub/components/com_flexicontent/assets/js/fc-deferred-css.js';
    $check(($d->scripts[$fallback][1] ?? null) === ['defer' => true], 'on: the script for strict Content Security Policy is added');
    $check(is_file($root . '/site/assets/js/fc-deferred-css.js'), 'on: that script exists');

    // The real loader of GLightbox
    $d = page('site', '1');
    flexicontent_html::loadFramework('glightbox');
    $js  = '/sub/components/com_flexicontent/librairies/glightbox/dist/js/glightbox.min.js';
    $css = '/sub/components/com_flexicontent/librairies/glightbox/dist/css/glightbox.min.css';
    $check(($d->scripts[$js][1] ?? null) === ['defer' => true], 'glightbox: script is deferred');
    $check(($d->styles[$css][1] ?? null) === $style, 'glightbox: style sheet does not block');

    // The places where the option applies, and those where it must not
    $html = file_get_contents($root . '/site/classes/helpers/html.php');
    $discussion = file_get_contents($root . '/plugins/flexicontent_fields/discussion/discussion.php');
    $check(str_contains($html, "\$document->addStyleSheet(\\Joomla\\CMS\\Uri\\Uri::root(true).'/components/com_flexicontent/assets/css/fcvote.css'"), 'fcvote.css stays blocking (stars are often seen at once)');
    $check(str_contains($html, "self::addDeferrableScript(\\Joomla\\CMS\\Uri\\Uri::root(true).'/components/com_flexicontent/assets/js/fcvote.js'"), 'fcvote.js can be deferred');
    $check(str_contains($html, 'if (self::deferAssets())') && str_contains($html, 'a.fc_dovote, [onclick*=\\\'fcvote_\\\']'), 'clicks made before fcvote.js runs are held');
    $check(str_contains($discussion, "addDeferrableStyle('plugins/flexicontent_fields/discussion/css/discussion.css'"), 'discussion.css can be deferred');
    $check(str_contains($discussion, "array('defer' => true)"), 'discussion.js stays deferred');

    $config = simplexml_load_file($root . '/admin/config.xml');
    $field = $config->xpath('//field[@name="defer_frontend_assets"]');
    $check(count($field) === 1 && (string) $field[0]['default'] === '0', 'the option exists and is off by default');
    $ini = file_get_contents($root . '/admin/language/en-GB/en-GB.com_flexicontent.ini');
    $check(preg_match('/^FLEXI_DEFER_FRONTEND_ASSETS="/m', $ini) && preg_match('/^FLEXI_DEFER_FRONTEND_ASSETS_DESC=".*DOMContentLoaded/m', $ini), 'the option is named, and warns about DOMContentLoaded');

    if ($failures) {
        echo "FAILED:\n - " . implode("\n - ", $failures) . "\n";
        exit(1);
    }
    echo "$checks checks passed\n";
}
