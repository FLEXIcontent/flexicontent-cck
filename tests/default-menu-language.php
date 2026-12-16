<?php
namespace Joomla\CMS {
    class Factory {
        public static function getApplication() { return new self; }
        public function isClient($client) { return false; }
        public function getLanguage() { return $this; }
        public function getTag() { return 'en-GB'; }
        public function getMenu(...$args) { return $this; }
        public function getItem($id) {
            return (object) ['id' => $id, 'query' => ['option' => 'com_flexicontent'], 'language' => $id === 8 ? 'fr-FR' : 'en-GB'];
        }
    }
}
namespace Joomla\CMS\Component {
    class ComponentHelper {
        public static function getParams($key) { return new self; }
        public function get($key, $default) { return $key === 'default_menuitem_preference' ? 2 : 7; }
    }
}
namespace Joomla\CMS\Language {
    class Multilanguage { public static function isEnabled() { return true; } }
    class Associations {
        public static function getAssociations($component, $table, $context, $id, ...$args) {
            return $id === 7 ? ['fr-FR' => (object) ['id' => 8]] : [];
        }
    }
}
namespace {
    $src = file_get_contents(dirname(__DIR__) . '/site/helpers/route.php');
    eval(substr($src, strpos($src, 'class FlexicontentHelperRoute')));
    $resolve = new ReflectionMethod('FlexicontentHelperRoute', '_setDefaultMenuitemId');
    foreach (['en-GB' => 7, 'fr-FR' => 8, 'de-DE' => 0, '*' => 7] as $language => $expected) {
        if ((int) $resolve->invoke(null, $language) !== $expected) throw new RuntimeException("Incorrect menu for $language");
    }
    foreach (['getCategoryRoute', 'getItemRoute'] as $method) {
        $at = strpos($src, 'static function ' . $method . '(');
        $block = substr($src, $at, strpos($src, "\n\t}", $at) - $at);
        if (!str_contains($block, '_setDefaultMenuitemId($language)')) throw new RuntimeException("$method lost its target language");
    }
}
