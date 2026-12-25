<?php
/**
 * The first save of a new item can be refused by a field that comes after an image field, e.g. for a wrong e-mail address.
 * The images that were uploaded in the form must be there for the next save. Runs the real save handler of the image field
 * and the real "abort" branch of the item model on real folders, no Joomla and no database.
 */
namespace Joomla\CMS {
    class Factory {
        public static $app, $db;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; }
    }
}
namespace Joomla\CMS\Language { class Text { public static function _($key) { return $key; } } }
namespace Joomla\Filesystem {
    class Path { public static function clean($path) { return preg_replace('#[/\\\\]+#', DIRECTORY_SEPARATOR, $path); } }
    class File {}
    class Folder {
        public static function create($path) { return is_dir($path) || mkdir($path, 0700, true); }
        public static function move($from, $to) { return file_exists($to) ? 'exists' : rename(rtrim($from, '/\\'), rtrim($to, '/\\')); }
        public static function copy($from, $to) {
            self::create($to);
            foreach (array_diff(scandir($from), array('.', '..')) as $name) is_dir("$from/$name") ? self::copy("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
            return true;
        }
        public static function delete($path) {
            foreach (array_diff(scandir($path), array('.', '..')) as $name) is_dir("$path/$name") ? self::delete("$path/$name") : unlink("$path/$name");
            return rmdir($path);
        }
    }
}
namespace {
    use Joomla\CMS\Factory;
    use Joomla\Filesystem\Folder;

    error_reporting(E_ALL);
    define('DS', DIRECTORY_SEPARATOR);
    define('FLEXI_J40GE', true);
    define('JPATH_SITE', sys_get_temp_dir() . DS . 'fc-refused-' . bin2hex(random_bytes(6)));
    Folder::create(JPATH_SITE . '/images');

    function source($path) { return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $path)); }
    function method($source, $name) {
        $start = strpos($source, 'function ' . $name . '(');
        return $start === false ? '' : substr($source, $start, strpos($source, "\n\t}", $start) - $start + 3);
    }

    Factory::$db = new class {
        public $log = array();
        public function quote($text) { return "'" . $text . "'"; }
        public function setQuery($sql) { $this->log[] = $sql; return $this; }
        public function execute() { return true; }
        public function loadResult() { return 3; }
    };
    Factory::$app = new class {
        public $input, $messages = array();
        public function __construct() {
            $this->input = new class {
                public $data = array();
                public function get($name, $default = null, $filter = '') { return $this->data[$name] ?? $default; }
                public function getCmd($name, $default = '') { return $this->data[$name] ?? $default; }
            };
        }
        public function getIdentity() { return new class { public $id = 3, $guest = 0; public function authorise() { return true; } }; }
        public function isClient($name) { return $name === 'site'; }
        public function enqueueMessage($text, $type = '') { $this->messages[] = $text; }
    };
    class flexicontent_security {
        public static function isIssuedTemporaryItemId($app, $id) { return strpos($id, '_2026_') === 0; }
        public static function isContainedPath($path, $base) { return strpos($path, $base) === 0; }
        public static function canAssignImageToField() { return true; }
    }
    $image_source = source('plugins/flexicontent_fields/image/image.php');
    eval('use Joomla\CMS\Factory; use Joomla\Filesystem\File; use Joomla\Filesystem\Path; use Joomla\Filesystem\Folder;
        class ImageField { public static $field_types = array("image"); public ' . method($image_source, 'onBeforeSaveField')
        . (($refused = method($image_source, 'onRefusedNewItem')) ? ' public ' . $refused : '') . '}');
    class FLEXIUtilities {
        public static function call_FC_Field_Func($type, $func, $args = null) {
            $field = new ImageField;
            if ($type === 'image' && method_exists($field, $func)) return call_user_func_array(array($field, $func), $args);
        }
    }

    // The branch of the item model that takes a refused new item away
    $model_source = source('admin/models/parentclassitem.php');
    $start = strpos($model_source, "		if (\$result === 'abort')\n		{\n			if (\$isNew)");
    $end = strpos($model_source, "\n		}\n", $start);
    if (!$start || !$end) { fwrite(STDERR, "The abort branch of store() was not found\n"); exit(1); }
    eval('class ItemModel { public $associations_context = "com_content.item"; function setId($id) {} function setError($text) {} function getError() { return ""; }
        function refuse($item, $isNew, $result = "abort") { $db = \Joomla\CMS\Factory::$db; ' . substr($model_source, $start, $end - $start + 4) . ' } }');

    $failures = array();
    $check = static function ($condition, $message) use (&$failures) { if (!$condition) $failures[] = $message; };
    $folders = static function () { return array_map('basename', glob(JPATH_SITE . '/images/*')); };
    $upload = static function ($id) { Folder::create(JPATH_SITE . "/images/item_{$id}_field_7/original"); file_put_contents(JPATH_SITE . "/images/item_{$id}_field_7/original/a.jpg", 'image'); };
    $save = static function ($id, $form_id) {
        Factory::$app->input->data = array('unique_tmp_itemid' => $form_id);
        $parameters = new class { public function get($name, $default = null) { return array('image_source' => 1, 'dir' => 'images')[$name] ?? $default; } };
        $field = (object) array('id' => 7, 'field_type' => 'image', 'iscore' => 0, 'label' => 'Photos', 'name' => 'photos', 'parameters' => $parameters);
        $text = (object) array('id' => 1, 'field_type' => 'title', 'iscore' => 1);
        $item = (object) array('id' => $id, 'fields' => array('title' => $text, 'photos' => $field));
        $post = array(); $file = null;
        (new ImageField)->onBeforeSaveField($field, $post, $file, $item);
        return $item;
    };

    try {
        $temporary = '_2026_12_24_10_00_00_abc';
        $upload($temporary);
        $item = $save(100, $temporary);
        $check($folders() === array('item_100_field_7'), 'the images move to the new item');
        (new ItemModel)->refuse($item, true);
        $check($folders() === array("item_{$temporary}_field_7"), 'a refused new item gives the images back to the form');

        $item = $save(101, $temporary);
        $check($folders() === array('item_101_field_7') && is_file(JPATH_SITE . '/images/item_101_field_7/original/a.jpg'), 'the next save has the images');

        $item = $save(102, '101');
        $check($folders() === array('item_101_field_7', 'item_102_field_7'), 'save as copy copies the images');
        (new ItemModel)->refuse($item, true);
        $check($folders() === array('item_101_field_7') && is_file(JPATH_SITE . '/images/item_101_field_7/original/a.jpg'), 'a refused copy leaves no folder, the images of the source stay');

        (new ItemModel)->refuse($save(101, '101'), false);
        (new ItemModel)->refuse($save(103, $temporary), true);
        $check($folders() === array('item_101_field_7'), 'a refused save of an existing item, or of a new item without uploads, changes no folder');
        $check(Factory::$app->messages === array(), 'no messages: ' . implode(' ', Factory::$app->messages));
    } finally {
        Folder::delete(JPATH_SITE);
    }

    if ($failures) { fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n"); exit(1); }
    echo "Images of a refused new item: 7 checks passed\n";
}
