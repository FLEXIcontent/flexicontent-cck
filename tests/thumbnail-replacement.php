<?php
/** Use the shipped phpThumb renderer with a real PNG and a disposable destination. */
define('_JEXEC', 1);
$_SERVER['DOCUMENT_ROOT'] = sys_get_temp_dir();
require dirname(__DIR__) . '/site/librairies/phpthumb/phpthumb.class.php';
class flexicontent_upload {
    public static function getExt($name) { return pathinfo($name, PATHINFO_EXTENSION); }
}
class RendererProbe extends phpThumb {
    public $config_imagemagick_path = '';
    public static $fail = false;
    public function RenderToFile($filename) {
        return parent::RenderToFile($filename) && !self::$fail;
    }
}
class File {
    public static function delete($name) { if (!unlink($name)) throw new RuntimeException('delete failed'); }
}
$source = file_get_contents(dirname(__DIR__) . '/plugins/flexicontent_fields/image/image.php');
$start = strpos($source, 'function imagePhpThumb(');
$source = str_replace('new phpThumb()', 'new RendererProbe()', $source);
$end = strpos($source, "\n\t}", $start);
eval('class ImageFixture { function _load_phpthumb() {} ' . substr($source, $start, $end - $start + 3) . '}');
$renderer = new ImageFixture;
function render($dir, $width) {
    global $renderer;
    return $renderer->imagePhpThumb($dir, $dir, 's_', 'sample.png', 'png', $width, $width, 85, 's', 0, 0, '', 0, '');
}
$dir = sys_get_temp_dir() . '/fc-image-' . bin2hex(random_bytes(6)) . '/';
mkdir($dir, 0700);
$target = $dir . 's_sample.png';
try {
    $image = imagecreatetruecolor(100, 100);
    imagepng($image, $dir . 'sample.png');
    foreach ([24, 36] as $size) {
        if (!render($dir, $size) || getimagesize($target)[0] !== $size) {
            throw new RuntimeException('Thumbnail size mismatch');
        }
    }
    // A failed render must leave the working thumbnail in place.
    RendererProbe::$fail = true;
    $before = hash_file('sha256', $target);
    if (render($dir, 18) || !is_file($target) || hash_file('sha256', $target) !== $before || glob($dir . '.fc-thumb-*')) {
        throw new RuntimeException('Lost the last complete thumbnail or leaked a temporary file');
    }
    echo "Thumbnail replacement and failure recovery passed\n";
} finally {
    foreach (array_diff(scandir($dir), ['.', '..']) as $file) unlink($dir . $file);
    rmdir($dir);
}
