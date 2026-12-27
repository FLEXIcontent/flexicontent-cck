<?php
/**
 * Image fields that use Joomla's media manager or the images of the article: two images with the same file name in
 * different folders must not share their thumbnails, nor must two fields with different sizes. The thumbnail that is
 * created, the one that is displayed and the one that the search suggestions show must be the same file.
 * Runs the real methods with doubles, no Joomla and no database.
 */
namespace Joomla\CMS\Uri { class Uri { public static function root($path = false) { return ''; } } }
namespace Joomla\Filesystem {
    class Path { public static function clean($path) { return preg_replace('#[/\\\\]+#', DIRECTORY_SEPARATOR, $path); } }
}
namespace {
    error_reporting(E_ALL);
    define('_JEXEC', 1);
    define('DS', DIRECTORY_SEPARATOR);
    define('_FC_CONTINUE_', 0);
    define('JPATH_SITE', sys_get_temp_dir() . DS . 'fc-thumbs-' . bin2hex(random_bytes(6)));

    function source($path) { return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $path)); }
    function method($source, $name) {
        $start = strpos($source, 'function ' . $name . '(');
        if ($start === false) { fwrite(STDERR, "Method not found: $name\n"); exit(1); }
        return substr($source, $start, strpos($source, "\n\t}", $start) - $start + 3);
    }
    class flexicontent_security { public static function isContainedPath($path, $base) { return true; } }
    require dirname(__DIR__) . '/site/classes/helpers/images.php';

    final class Parameters {
        private $data;
        public function __construct(array $data) { $this->data = $data; }
        public function get($name, $default = null) { return $this->data[$name] ?? $default; }
    }
    $plugin = source('plugins/flexicontent_fields/image/image.php');
    $display = var_export(dirname(__DIR__) . '/plugins/flexicontent_fields/image/tmpl_common/prepare_value_display.php', true);
    eval('use Joomla\Filesystem\Path; class ImageField { public static $isHtmlViewFE = false, $value_only_displays = array("display_small_src" => 0);
        function unserialize_array($value) { return unserialize($value); }
        static function safeLinkUrl($url) { return $url; }
        static function mediaTopDirectory($field) { return "images"; }
        static function resolveMediaImage($path, $top) { return $path; }
        static function isSafeImagePath($path, $subdirectories = false) { return $path !== ""; }
        ' . method($plugin, 'getThumbPaths') . '
        function show($field, $value, $orig_urlpath, $thumb_urlpath) {
            $dir_url = "images/fc"; $extra_prefix = ""; $prop = "display_small_src"; $i = -1; $n = 0; $is_ingroup = $use_ingroup = 0; $isSingle = false; $isMatchedItemView = false;
            $usetitle = $usealt = $usedesc = $usecust1 = $usecust2 = $uselegend = $useogp = 0; $alt_image_prefix = $cust1_label = $cust2_label = $view = $tooltip_class = ""; $thumb_size = 1; $grouptype = 0; $item = (object) array("id" => 4);
            include ' . $display . ';
            return $field->thumbs_src["small"][0]; } }');
    eval('class SearchTask { private $option = "com_flexicontent"; function _acDecodeValue($raw) { return unserialize($raw); } public ' . method(source('site/tasks/core.php'), '_imageFieldSrc') . ' }');

    $failures = array();
    $check = static function ($condition, $message) use (&$failures) { if (!$condition) $failures[] = $message; };
    $plugin_object = new ImageField;
    $created = static function ($mode, $field_id, $path) use ($plugin_object) {
        $field = (object) array('id' => $field_id, 'untranslatable' => 0, 'parameters' => new Parameters(array('image_source' => $mode, 'dir' => 'images/fc')));
        $value = $mode === -1 ? array('originalname' => basename($path), 'image_path' => $path) : array('originalname' => $path);
        $folder = $plugin_object->getThumbPaths($field, (object) array('id' => 4, 'lang_parent_id' => 0), $value)[2];
        return str_replace('\\', '/', substr($folder, strlen(JPATH_SITE) + 1)) . 's_' . basename(urldecode($path));
    };

    try {
        mkdir(JPATH_SITE);
        $paths = array('images/tours/1.jpg', 'images/hotels/1.jpg', 'images/tours/city/1.jpg', 'images/1.jpg');

        foreach (array(-2, -1) as $mode) {
            $files = array();
            foreach ($paths as $path) foreach (array(7, 8) as $field_id) $files[] = $created($mode, $field_id, $path);
            $check(count(array_unique($files)) === 8, "mode $mode: each folder and each field has own thumbnails");
            $check($created($mode, 7, 'images/tours/2.jpg') !== $files[0] && dirname($created($mode, 7, 'images/tours/2.jpg')) === dirname($files[0]), "mode $mode: images of one folder stay together");
        }
        $check($created(-2, 7, 'images/my tours/1.jpg') === $created(-2, 7, 'images/my%20tours/1.jpg'), 'an encoded path is the same folder');

        foreach ($paths as $path) {
            $file = $created(-2, 7, $path);
            $field = (object) array('id' => 7, 'using_default_value' => false, 'parameters' => new Parameters(array()), 'thumbs_src' => array(), 'thumbs_path' => array());
            $value = serialize(array('originalname' => $path));
            $check($plugin_object->show($field, $value, array(), 'images/fc') === '/' . $file, 'media manager: the created thumbnail is displayed: ' . $path);

            foreach (array(-2 => $value, -1 => serialize(array('originalname' => basename($path), 'image_path' => $path))) as $mode => $raw) {
                $file = $created($mode, 7, $path);
                @mkdir(dirname(JPATH_SITE . '/' . $file), 0700, true); file_put_contents(JPATH_SITE . '/' . $file, 'thumb');
                $src = (new SearchTask)->_imageFieldSrc((object) array('id' => 7), array('image_source' => $mode, 'dir' => 'images/fc'), 4, $raw);
                $check($src === $file, "mode $mode: the suggestions show the created thumbnail: $path");
            }
        }

        // The display method calculates the folder of the article images itself
        $check(strpos($plugin, "flexicontent_images::thumbSubfolder('intro_full', \$field->id, \$image_IF['image_path'])") !== false, 'article images: the display uses the same folder');
    } finally {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(JPATH_SITE, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $path) $path->isDir() ? rmdir($path) : unlink($path);
        rmdir(JPATH_SITE);
    }

    if ($failures) { fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n"); exit(1); }
    echo "Thumbnail folders of picked images: 18 checks passed\n";
}
