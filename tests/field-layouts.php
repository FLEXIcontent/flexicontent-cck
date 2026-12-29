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

    // A file value alone does not imply that the layout will show a View link.
    $fields = dirname(__DIR__) . '/plugins/flexicontent_fields/';
    foreach (['file', 'mediafile'] as $type) {
        $source = file_get_contents($fields . "$type/$type.php");
        $render = strpos($source, 'include(self::getViewPath', strpos($source, '$viewinside'));
        $loader = strpos($source, "loadFramework('glightbox')");
        if (!$render || !$loader || $loader < $render || strpos($source, "'fcfile_glightbox'") < $render) {
            throw new RuntimeException("$type loads GLightbox before the layout decides whether it needs it");
        }
    }

    // Run the field's view-mode selection and the actual View button markup with no frontend assets.
    define('FLEXI_NO_SITE_ASSETS', true);
    foreach (['file/InlineBoxes', 'mediafile/InlineBoxes', 'mediafile/InlineBoxes_fa'] as $case) {
        [$type, $layout] = explode('/', $case);
        $source = file_get_contents($fields . "$type/$type.php");
        $field = (object) ['parameters' => new class {
            public function get($name, $default) { return $name === 'viewinside' ? '0' : $default; }
        }];
        $start = strpos($source, '$viewinside');
        eval(substr($source, $start, strpos($source, '$mediapath', $start) - $start));
        $template = file_get_contents($fields . "$type/tmpl/value_$layout.php");
        $start = strpos($template, '$view_link = $dl_link');
        $actions_arr = [];
        $dl_link = '/download?id=1';
        $viewtext = $viewinfo = 'View';
        $lightbox_title = $file_classes = '';
        $compact_display = 0;
        eval(substr($template, $start, strpos($template, '$fancybox_needed', $start) - $start));
        $link = $actions_arr[0] ?? '';
        if (!str_contains($link, '<a href="/download?id=1&amp;method=view"')
            || !str_contains($link, 'fcfile_glightbox') || str_contains($link, 'onclick=')) {
            throw new RuntimeException("$case needs a working link without Fancybox");
        }
    }
}
