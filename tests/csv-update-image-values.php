<?php
/**
 * CSV import that updates an item: the images of an image field that the file does not name, or names again, are kept.
 * Runs the real save method of the image field with doubles, no Joomla and no database.
 */
namespace Joomla\CMS {
    class Factory {
        public static $app;
        public static function getApplication() { return self::$app; }
    }
}
namespace Joomla\Filesystem {
    class Path {
        public static function clean($path) { return preg_replace('#[/\\\\]+#', DIRECTORY_SEPARATOR, $path); }
        public static function canChmod($path) { return false; }
    }
    class File { public static function copy($from, $to) { return copy($from, $to); } }
    class Folder { public static function create($path) { return mkdir($path, 0700, true); } }
}
namespace {
    use Joomla\CMS\Factory;
    use Joomla\Filesystem\File;
    use Joomla\Filesystem\Folder;
    use Joomla\Filesystem\Path;

    error_reporting(E_ALL);
    define('DS', DIRECTORY_SEPARATOR);
    define('JPATH_SITE', sys_get_temp_dir() . DS . 'fc-csv-image-' . bin2hex(random_bytes(6)));
    foreach (array('', '/import', '/images', '/images/a', '/fields') as $folder) mkdir(JPATH_SITE . $folder, 0700);

    class flexicontent_security {
        public static function isContainedPath($path, $root) { return strpos($path, $root) === 0; }
        public static function unserialize($value) { return @unserialize($value, array('allowed_classes' => false)); }
    }
    class flexicontent_html { public static function dataFilter($value) { return $value; } }
    class InputDouble {
        public $data = array();
        public function get($name, $default = null, $filter = 'cmd') { return $this->data[$name] ?? $default; }
        public function set($name, $value) { $this->data[$name] = $value; }
    }
    class ParametersDouble {
        public $data;
        public function __construct($data) { $this->data = $data; }
        public function get($name, $default = null) { return $this->data[$name] ?? $default; }
    }
    /** The file manager task that copies a file of the import folder: the new names are the keys */
    class FlexicontentControllerFilemanager {
        public $runMode;
        public function addlocal($file, &$messages) {
            $name = stripslashes(trim(Factory::$app->input->get('file-filter-re'), '^$'));
            return is_file(JPATH_SITE . '/import/' . $name) ? array('new-' . $name => 5) : array();
        }
    }

    function methodSource($source, $name) {
        $start = strpos($source, 'function ' . $name . '(');
        if ($start === false) throw new RuntimeException('Method not found: ' . $name);
        return substr($source, $start, strpos($source, "\n\t}", $start) - $start + 3);
    }
    $source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/plugins/flexicontent_fields/image/image.php'));
    $code = "namespace Fixture;\nuse Joomla\\CMS\\Factory; use Joomla\\Filesystem\\{File, Folder, Path};\n"
        . 'use flexicontent_security, flexicontent_html, FlexicontentControllerFilemanager;' . "\n"
        . 'class ImageField { public static $field_types = array("image"), $csv_tags = array("Alt" => "alt"); public $stored = array();'
        . 'function getStoredFilenames($field, $item) { return $this->stored; }'
        . 'function unserialize_array($v, $a = false, $b = false) { $v = is_string($v) ? @unserialize($v) : $v; return is_array($v) ? $v : false; }'
        . 'static function mediaTopDirectory($field) { return "images"; }'
        . 'static function isSafeImagePath($path, $sub = false) { return is_scalar($path) && $path !== ""; }'
        . 'static function isRasterImage($name) { return true; }'
        . 'static function safeLinkUrl($url) { return $url; }'
        . 'static function resolveMediaImage($path, $top) { return is_file(JPATH_SITE . "/" . $path); }'
        . 'public ' . methodSource($source, 'onBeforeSaveField') . '}';
    eval($code);

    $app = Factory::$app = new class { public $input; public function enqueueMessage() {} };
    $image = imagecreatetruecolor(4, 4);
    foreach (array('/import/in-folder.png', '/images/a/1.png') as $file) imagepng($image, JPATH_SITE . $file);

    // Returns the names after an import of these values, and the files that the save would remove
    $import = static function ($mode, array $columns, array $post, array $stored) use ($app) {
        $app->input = new InputDouble;
        $app->input->data = array('task' => 'importcsv', 'import_media_folder' => 'import', 'id_col' => 3, 'import_columns' => $columns);
        $field = (object) array('id' => 7, 'name' => 'photo', 'label' => 'Photo', 'field_type' => 'image',
            'parameters' => new ParametersDouble(array('image_source' => $mode, 'dir' => 'fields', 'use_alt' => 1)));
        $item = (object) array('id' => 3); $file = null;
        $plugin = new Fixture\ImageField; $plugin->stored = $stored;
        $plugin->onBeforeSaveField($field, $post, $file, $item);
        $values = array_map(static function ($v) { return is_string($v) && ($a = @unserialize($v)) ? $a : $v; }, $post);
        return array(array_column($values, 'originalname'), $field->delete_filenames ?? array(), $values);
    };

    $failures = array();
    $check = static function ($condition, $message) use (&$failures) { if (!$condition) $failures[] = $message; };
    $old = array('originalname' => 'photo.jpg', 'alt' => 'A');

    try {
        list($names, $removed, $values) = $import('0', array('id', 'title'), array($old), array('photo.jpg'));
        $check($names === array('photo.jpg') && !$removed && $values[0]['alt'] === 'A', 'file manager image that the CSV file does not name is kept');

        list($names, $removed) = $import('0', array('id', 'photo'), array('photo.jpg'), array('photo.jpg'));
        $check($names === array('photo.jpg') && !$removed, 'file manager image that the CSV file names again is kept');

        list($names, $removed) = $import('0', array('id', 'photo'), array('in-folder.png'), array('photo.jpg'));
        $check($names === array('new-in-folder.png') && $removed === array('photo.jpg'), 'image of the import folder replaces the old one');

        list($names, $removed) = $import('0', array('id', 'photo'), array('missing.png'), array('photo.jpg'));
        $check($names === array() && !$removed, 'a missing image of the import removes no file');

        list($names) = $import('-2', array('id'), array(array('originalname' => 'images/a/1.png')), array('images/a/1.png'));
        $check($names === array('images/a/1.png'), 'media manager image that the CSV file does not name is kept');

        list($names) = $import('-2', array('id', 'photo'), array('images/a/1.png'), array('images/a/1.png'));
        $check($names === array('images/a/1.png'), 'media manager image keeps its subfolder');

        list($names) = $import('-2', array('id', 'photo'), array('in-folder.png'), array('images/a/1.png'));
        $check($names === array('images/in-folder.png') && is_file(JPATH_SITE . '/images/in-folder.png'), 'media manager image of the import folder is used');

        // Folder mode: a file of the import folder that is meant for another item has the same name
        mkdir(JPATH_SITE . '/fields/item_3_field_7/original', 0700, true);
        file_put_contents($own = JPATH_SITE . '/fields/item_3_field_7/original/in-folder.png', 'own image');
        list($names) = $import('1', array('id'), array(array('originalname' => 'in-folder.png')), array('in-folder.png'));
        $check($names === array('in-folder.png') && file_get_contents($own) === 'own image', 'the image folder of the item is not touched');
    } finally {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(JPATH_SITE, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $path) $path->isDir() ? rmdir($path) : unlink($path);
        rmdir(JPATH_SITE);
    }

    // The import tells the field which columns the file has
    $import_source = file_get_contents(dirname(__DIR__) . '/admin/controllers/import.php');
    $check(strpos($import_source, "\$jinput->set('import_columns', \$conf['columns']);") !== false, 'the import passes the columns of the file');

    if ($failures) { fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n"); exit(1); }
    echo "CSV update of image fields: 9 checks passed\n";
}
