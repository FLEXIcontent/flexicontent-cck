<?php
/**
 * Thumbnails that are only older than their original (every thumbnail after a site move that changed the file times):
 * with the component option "thumb_refresh_limit" a page view renews them until the time is used up and shows the
 * existing ones for the other images, a later page view continues. Without the option every page view renews all of them.
 * Missing thumbnails, thumbnails of a wrong size and callers other than the page view are never limited.
 * An image that cannot be renewed does not use up the time. The WebP variant of an image that waits is left alone,
 * and a missing WebP variant is made at once from a renewed thumbnail.
 * Runs the real rebuildThumbs() of the image field on files in a temporary folder, no Joomla and no database.
 */
namespace Joomla\Registry {
    class Registry {
        public $data;
        public function __construct($data = array()) { $this->data = $data; }
        public function get($name, $default = null) { return $this->data[$name] ?? $default; }
    }
}
namespace Joomla\CMS {
    class Factory { public static function getApplication() { return new \Joomla\Registry\Registry(array('tmp_path' => FC_TEST_ROOT)); } }
}
namespace Joomla\CMS\Component {
    class ComponentHelper {
        public static $options = array();
        public static function getParams($name) { return new \Joomla\Registry\Registry($name === 'com_flexicontent' ? self::$options : array()); }
    }
}
namespace Joomla\Filesystem {
    class Path { public static function clean($path) { return preg_replace('#[/\\\\]+#', DIRECTORY_SEPARATOR, $path); } }
}
namespace {
    use Joomla\CMS\Component\ComponentHelper;

    error_reporting(E_ALL);
    if (PHP_SAPI !== 'cli') exit;
    define('DS', DIRECTORY_SEPARATOR);
    define('FC_TEST_ROOT', sys_get_temp_dir() . DS . 'fc-thumb-limit-' . bin2hex(random_bytes(6)));
    mkdir(FC_TEST_ROOT . '/original', 0700, true);

    function source($path) { return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $path)); }
    function method($source, $name) {
        $start = strpos($source, 'function ' . $name . '(');
        return $start === false ? '' : substr($source, $start, strpos($source, "\n\t}", $start) - $start + 3);
    }

    const SIZES = array('l' => 80, 'm' => 40, 's' => 20, 'b' => 10);
    $image = source('plugins/flexicontent_fields/image/image.php');
    $methods = 'public ' . method($image, 'rebuildThumbs') . ' public ' . method($image, 'generateWebpVariant');
    foreach (array('thumbnailFits', 'isThumbnailOutdated', 'generateThumbnailOnce', 'isRasterImage') as $name) $methods .= ' public static ' . method($image, $name);

    /** One class per page view: the image field keeps what it did per request in static variables */
    $request = static function (array $settings = array(), array $failing = array()) use ($methods) {
        static $n = 0;
        $class = 'ThumbsOfRequest' . ++$n;
        eval('use Joomla\CMS\Component\ComponentHelper; use Joomla\CMS\Factory; use Joomla\Filesystem\Path;
            class ' . $class . ' {
                public static $default_widths = SIZES, $default_heights = SIZES, $webp_sizes = array("l", "m", "s");
                public static $limit_next_refresh = false, $refresh_spent = 0.0;
                public $renders = array(), $field, $failing = array();
                public function unserialize_array($value) { return false; }
                public function getThumbPaths($field, $item, $value) { return array(FC_TEST_ROOT . DS . "original" . DS . $value["originalname"], FC_TEST_ROOT . DS . "original", FC_TEST_ROOT, 7, ""); }
                public function protectImagePath($field, $path) {}
                /** Stands for phpThumb: 30 ms of work per thumbnail, a white picture (the old thumbnails are black), then the WebP variant as the real create_thumb() makes it */
                public function create_thumb(&$field, $filename, $size, $src_path = "", $dest_path = "", $copy_original = 0, $extra_prefix = "") {
                    $this->renders[] = $size . "_" . $filename; usleep(30000);
                    if (in_array($filename, $this->failing, true)) return false;
                    $picture = imagecreatetruecolor(SIZES[$size], SIZES[$size]); imagefill($picture, 0, 0, 0xFFFFFF);
                    $result = imagepng($picture, $dest_path . DS . $size . "_" . $filename);
                    if ($result && (int) $field->parameters->get("generate_webp", 0) && in_array($size, static::$webp_sizes))
                        $this->generateWebpVariant($dest_path . DS . $size . "_" . $filename, $dest_path . DS . $size . "_" . preg_replace("/\.[^.]+$/", "", $filename), 80);
                    return $result;
                }
                /** The page view, as onDisplayFieldValue() calls it; returns what the layouts get */
                public function display($name) { $value = array("originalname" => $name); $item = new stdClass; self::$limit_next_refresh = true; $ok = $this->rebuildThumbs($this->field, $value, $item); return $ok ? $value : false; }
                /** Every other caller: the item form, saving an item */
                public function other($name) { $value = array("originalname" => $name); $item = new stdClass; return $this->rebuildThumbs($this->field, $value, $item); }
                public function done() { $list = $this->renders; $this->renders = array(); clearstatcache(); return $list; }
                ' . $methods . '
            }');
        $thumbs = new $class; $thumbs->failing = $failing;
        $settings += array('generate_webp' => 0);
        foreach (SIZES as $size => $px) $settings += array('w_' . $size => $px, 'h_' . $size => $px, 'method_' . $size => 1, 'use_watermark_' . $size => 0, 'copy_original_' . $size => 0);
        $thumbs->field = (object) array('id' => 7, 'parameters' => new \Joomla\Registry\Registry($settings));
        return $thumbs;
    };

    /** Six images of 100 x 100, every thumbnail of the right size and older than its original. $webp: also WebP variants, older than the thumbnails */
    $names = array('a.png', 'b.png', 'c.png', 'd.png', 'e.png', 'f.png');
    $outdate = static function ($webp = false) use ($names) {
        $now = time();
        array_map('unlink', glob(FC_TEST_ROOT . '/*.webp'));
        foreach ($names as $name) {
            imagepng(imagecreatetruecolor(100, 100), FC_TEST_ROOT . '/original/' . $name); touch(FC_TEST_ROOT . '/original/' . $name, $now - 500);
            foreach (SIZES as $size => $px) {
                $thumb = FC_TEST_ROOT . '/' . $size . '_' . $name; imagepng(imagecreatetruecolor($px, $px), $thumb); touch($thumb, $now - 1000);
                if ($webp && $size !== 'b') { $variant = substr($thumb, 0, -4) . '.webp'; imagewebp(imagecreatetruecolor($px, $px), $variant, 80); touch($variant, $now - 2000); }
            }
        }
        clearstatcache();
        return $now;
    };
    $variants = static function () { clearstatcache(); return array_map('basename', glob(FC_TEST_ROOT . '/*.webp')); };
    $is_new = static function ($file) { return (imagecolorat(imagecreatefromwebp(FC_TEST_ROOT . '/' . $file), 5, 5) & 0xFF) > 127; };
    $all = static function ($name) { return array('l_' . $name, 'm_' . $name, 's_' . $name, 'b_' . $name); };
    $sizes = static function ($value) { return $value ? array($value['size_w_l'] ?? 0, $value['size_w_m'] ?? 0, $value['size_w_s'] ?? 0, $value['size_w_b'] ?? 0) : array(); };

    $failures = array(); $checks = 0;
    $check = static function ($condition, $message) use (&$failures, &$checks) { $checks++; if (!$condition) $failures[] = $message; };

    try {
        // No limit (the default): one page view renews everything, as before
        $outdate(); ComponentHelper::$options = array();
        $view = $request(); $shown = array_map(array($view, 'display'), $names);
        $check(count($view->done()) === 24, 'without the option a page view renews all 24 thumbnails');
        $outdate(); ComponentHelper::$options = array('thumb_refresh_limit' => '0');
        $view = $request(); array_map(array($view, 'display'), $names);
        $check(count($view->done()) === 24, 'the option set to 0 is no limit');

        // A limit of 0.05 s: the first image takes 4 x 30 ms, so the time is used up after it
        $outdate(); ComponentHelper::$options = array('thumb_refresh_limit' => '0.05');
        $view = $request(); $limited = array_map(array($view, 'display'), $names);
        $check($view->done() === $all('a.png'), 'with the option a page view stops renewing when the time is used up, after all sizes of an image');
        $check($limited == $shown && $sizes($limited[5]) === array(80, 40, 20, 10), 'the layouts get the same values with and without the limit');
        $check(!array_filter(array_map(array($view, 'display'), $names), static function ($value) { return !$value; }) && $view->done() === array(), 'a second display in the same page view renews nothing more');

        // The next page view continues. Missing and wrong-size thumbnails are made although the time is used up
        $view = $request();
        $view->display('a.png'); $view->display('b.png');
        $check($view->done() === $all('b.png'), 'the next page view leaves the renewed image alone and renews the next one');
        unlink(FC_TEST_ROOT . '/m_e.png'); imagepng(imagecreatetruecolor(33, 33), FC_TEST_ROOT . '/s_f.png'); touch(FC_TEST_ROOT . '/s_f.png', time() - 1000); clearstatcache();
        $e = $view->display('e.png'); $f = $view->display('f.png');
        $check($view->done() === array('m_e.png', 's_f.png'), 'a missing thumbnail and one of a wrong size are made at once, the other sizes wait');
        $check($sizes($f) === array(80, 40, 20, 10) && $e && getimagesize(FC_TEST_ROOT . '/m_e.png')[0] === 40, 'the new sizes reach the layouts');

        // Callers other than the page view are not limited, also for an image that this request left waiting
        $view->display('c.png');
        $check($view->done() === array(), 'the image after the limit waits');
        $check($view->other('c.png') === true && $view->done() === $all('c.png'), 'the item form and the save renew a waiting image at once');
        $check($view->other('c.png') === true && $view->display('c.png') && $view->done() === array(), 'and only once');
        $check($view->other('d.png') === true && $view->done() === $all('d.png'), 'a caller other than the page view has no limit');

        // Later page views finish the two images that were renewed in part: nothing is outdated any more after them
        $view = $request(); array_map(array($view, 'display'), $names);
        $check($view->done() === array('l_e.png', 's_e.png', 'b_e.png'), 'a later page view renews the other sizes of an image');
        $view = $request(); array_map(array($view, 'display'), $names);
        $check($view->done() === array('l_f.png', 'm_f.png', 'b_f.png'), 'and the page view after it renews the last image');
        $view = $request(); array_map(array($view, 'display'), $names);
        $check($view->done() === array(), 'then nothing is left to renew');

        // An image that cannot be renewed stands first on the page: its time is not counted, so every page view still renews one of the others
        $outdate(); ComponentHelper::$options = array('thumb_refresh_limit' => '0.05');
        $view = $request(array(), array('a.png')); $shown = array_map(array($view, 'display'), $names);
        $check($view->done() === array_merge($all('a.png'), $all('b.png')) && $sizes($shown[0]) === array(80, 40, 20, 10), 'an image that cannot be renewed keeps its old thumbnails and does not use up the time of the image after it');
        $view = $request(array(), array('a.png')); array_map(array($view, 'display'), $names);
        $check($view->done() === array_merge($all('a.png'), $all('c.png')), 'and the next page view renews the image after that');
        for ($views = 0; $views < 3; $views++) { $view = $request(array(), array('a.png')); array_map(array($view, 'display'), $names); $left = $view->done(); }
        $view = $request(array(), array('a.png')); array_map(array($view, 'display'), $names);
        $check($left === array_merge($all('a.png'), $all('f.png')) && $view->done() === $all('a.png'), 'until only the image that cannot be renewed is left');

        // WebP variants, with the real generateWebpVariant(). A missing one is made at once, like a missing thumbnail, and never from the old picture:
        // its thumbnail is renewed first although the time is used up. The size that has no WebP variant waits
        if (function_exists('imagewebp')) {
            $outdate(); ComponentHelper::$options = array('thumb_refresh_limit' => '0.05');
            $view = $request(array('generate_webp' => 1)); array_map(array($view, 'display'), $names);
            $expected = $all('a.png'); foreach (array_slice($names, 1) as $name) $expected = array_merge($expected, array_slice($all($name), 0, 3));
            $check($view->done() === $expected, 'a thumbnail whose WebP variant is missing is renewed at once, the size without a WebP variant waits');
            $check(count($variants()) === 18 && count(array_filter($variants(), $is_new)) === 18, 'every missing WebP variant is made in that page view, from the new picture');

            // WebP variants that exist and are older: they wait with their thumbnail, then follow it
            $now = $outdate(true);
            $view = $request(array('generate_webp' => 1)); array_map(array($view, 'display'), $names);
            $check($view->done() === $all('a.png') && $is_new('l_a.webp') && !$is_new('l_f.webp') && filemtime(FC_TEST_ROOT . '/l_f.webp') === $now - 2000, 'the WebP variant of a waiting image is not written again from the old thumbnail');
            for ($views = 0; $views < 5; $views++) { $view = $request(array('generate_webp' => 1)); array_map(array($view, 'display'), $names); $view->done(); }
            $check(count($variants()) === 18 && count(array_filter($variants(), $is_new)) === 18, 'after enough page views every WebP variant shows the new picture');

            // Without a limit nothing changes: every thumbnail and every WebP variant is renewed by the first page view
            $outdate(true); ComponentHelper::$options = array();
            $view = $request(array('generate_webp' => 1)); array_map(array($view, 'display'), $names);
            $check(count($view->done()) === 24 && count(array_filter($variants(), $is_new)) === 18, 'without the option one page view renews all thumbnails and all WebP variants');
        }

        // Only the two display calls ask for the limit, and the option exists with "no limit" as its default
        $display = method($image, 'onDisplayFieldValue');
        $check(substr_count($image, 'self::$limit_next_refresh = true;') === 2
            && strpos($display, "self::\$limit_next_refresh = true;\n\t\t\t\tif (plgFlexicontent_fieldsImage::rebuildThumbs(\$field, \$value, \$item))") !== false
            && strpos($display, "self::\$limit_next_refresh = true;\n\t\t\t\tif (\$this->rebuildThumbs(\$field, \$image_DF, \$item, true))") !== false,
            'only the two display calls ask for the limit');
        $option = simplexml_load_file(dirname(__DIR__) . '/admin/config.xml')->xpath('//field[@name="thumb_refresh_limit"]');
        $check(count($option) === 1 && (string) $option[0]['default'] === '0' && (string) $option[0]['type'] === 'number' && (string) $option[0]['min'] === '0', 'the component option exists, takes numbers from 0 up, and its default is no limit');
        $texts = source('admin/language/en-GB/en-GB.com_flexicontent.ini');
        $check($option && preg_match('/^' . $option[0]['label'] . '=".+"$/m', $texts) && preg_match('/^' . $option[0]['description'] . '=".+"$/m', $texts), 'the option has a label and a description');
        $check($option && preg_match('/^' . $option[0]['description'] . '=".*only older are renewed together or not at all.*cached page is built again.*"$/m', $texts), 'the description says which sizes are renewed together and what a cached page does');
    } finally {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(FC_TEST_ROOT, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $path) $path->isDir() ? rmdir($path) : unlink($path);
        rmdir(FC_TEST_ROOT);
    }

    if ($failures) { fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n"); exit(1); }
    echo "Time limit for renewing outdated thumbnails: " . $checks . " checks passed\n";
}
