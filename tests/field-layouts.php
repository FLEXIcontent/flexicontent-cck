<?php
namespace Joomla\CMS\HTML {
    class HTMLHelper { public static function _($key, $v, $text) { return (object) ['value' => $v, 'text' => $text]; } }
}
namespace Joomla\CMS\Language {
    class Text { public static function sprintf($key, $value) { return $value; } }
}
namespace Joomla\Filesystem {
    class Folder { public static function files($path, $filter) { return ['value_default.php']; } }
}
namespace {
    define('_JEXEC', true);
    $dir = dirname(__DIR__) . '/admin/elements/';
    $file = $dir . 'fieldlayoutfiles.php';
    if (is_file($file)) require $file;
    $field = new class {
        public $value, $form, $fieldname, $group, $element = ['default' => 'default'];
        public function choices($source, $stored) {
            $this->value = $stored;
            $options = [];
            $override = '/template';
            $start = strpos($source, 'if ($override &&');
            if ($start !== false) eval(substr($source, $start, strpos($source, "\n\t\t}", $start) + 4 - $start));
            return array_column($options, 'value');
        }
    };
    $src = file_get_contents($dir . 'fcfilelist.php');
    if ($field->choices($src, 'equipes2') !== ['equipes2']) throw new RuntimeException('Lost saved layout');
    if ($field->choices($src, 'default')) throw new RuntimeException('Unstored XML default listed as missing');
    $files = FlexicontentFieldLayoutFiles::files($dir, '', $dir);
    if ($files !== ['value_default.php']) throw new RuntimeException('Duplicate overrides');
    $src = file_get_contents($dir . 'fclayout.php');
    $directory = '/plugins/flexicontent_fields/toolbar/tmpl';
    $value = 'default';
    $start = strpos($src, 'if (trim($directory');
    eval(substr($src, $start, strpos($src, "\n\t\t}", $start) + 4 - $start));
    if ($value !== 'sharing_button') throw new RuntimeException('Toolbar default is not a file name');
}
