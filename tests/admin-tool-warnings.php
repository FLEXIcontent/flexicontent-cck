<?php
/** Exercise the permission descriptions and the standalone HTML version layout without a live update request. */
namespace Joomla\CMS\Access {
    class Access {
        public static function getActionsFromFile(...$args) {
            return [(object) ['name' => 'core.edit'], (object) ['name' => 'core.create', 'description' => 'CREATE_DESC']];
        }
    }
}
namespace Joomla\String {
    class StringHelper {
        public static function substr(...$args) { return substr(...$args); }
    }
}
namespace Joomla\CMS {
    class Factory {
        public static function getApplication() { return new self; }
        public static function getContainer() { return new self; }
        public function getConfig() { return $this; }
        public function getDocument() { return $this; }
        public function getSession() { return $this; }
        public function getIdentity() { return $this; }
        public function authorise(...$args) { return false; }
        public function get($key, ...$args) {
            if (!is_array($key)) return $this;
            if (!is_callable($key)) throw new \RuntimeException('Missing release callback');
            return ['current_version' => '5.5-test', 'channel' => 'beta', 'connect' => 0];
        }
        public function createCacheController(...$args) { return $this; }
        public function setCaching($value) {}
        public function setLifeTime($value) {}
    }
}
namespace Joomla\CMS\Component {
    class ComponentHelper {
        public static function getParams($name) { return \Joomla\CMS\Factory::getApplication(); }
    }
}
namespace Joomla\CMS\Language { class Text { public static function _($key) { return $key; } } }
namespace Joomla\CMS\Session { class Session { public static function getFormToken() { return 'token'; } } }
namespace Joomla\CMS\MVC\View {
    class HtmlView {
        public $check;
        public function getLayout() { return 'fversion'; }
        public function getModel($name) { return null; }
        public function display($tpl = null) { require __DIR__ . '/../admin/views/flexicontent/tmpl/fversion.php'; }
    }
}
namespace {
    define('_JEXEC', 1);
    define('JPATH_ADMINISTRATOR', __DIR__);
    set_error_handler(static function ($level, $message, $file, $line) {
        throw new ErrorException($message, 0, $level, $file, $line);
    });
    require __DIR__ . '/../admin/helpers/debug.php';
    $actions = UsersHelperDebug::getDebugActions('com_flexicontent');
    if ($actions !== ['edit' => ['core.edit', ''], 'create' => ['core.create', 'CREATE_DESC']]) {
        throw new RuntimeException('Missing or incorrect permission descriptions');
    }
    require __DIR__ . '/../admin/views/flexicontent/view.html.php';
    ob_start();
    (new FlexicontentViewFlexicontent)->display();
    $html = ob_get_clean();
    foreach (['5.5-test', 'FLEXI_UPDATE_CHANNEL_BADGE_BETA', 'FLEXI_CONNECTION_FAILED'] as $expected) {
        if (!str_contains($html, $expected)) throw new RuntimeException("Missing version detail: $expected");
    }
    echo "PASS: Optional permission descriptions and standalone version details\n";
}
