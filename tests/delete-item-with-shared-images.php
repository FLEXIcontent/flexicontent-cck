<?php
/**
 * Translations can use the images of the item in the default language. When that item is deleted, its translations
 * must keep the images. Runs the real delete handler of the image field on real folders, SQLite and no installed Joomla.
 */
namespace Joomla\CMS {
    class Factory {
        public static $app;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new self; }
        public function get($name) { return \FlexicontentModelItems::$db; }
    }
}
namespace Joomla\CMS\Table {
    class Content {
        public static $fail, $unchanged;
        private $db;
        public function __construct($db) { $this->db = $db; }
        public function load($id) { return true; }
        public function getError() { return 'locked'; }
        public function delete($id) {
            if ($id === self::$fail) return false;
            if ($id !== self::$unchanged) $this->db->exec("DELETE FROM content WHERE id = $id; DELETE FROM associations WHERE id = $id");
            return true;
        }
    }
}
namespace Joomla\Filesystem {
    class Path { public static function clean($path) { return preg_replace('#[/\\\\]+#', DIRECTORY_SEPARATOR, $path); } }
    class Folder {
        public static $fail = false, $failDelete = false;
        public static function copy($from, $to, $path = '', $force = false) {
            if (self::$fail && str_contains($to, self::$fail)) throw new \RuntimeException('Cannot create destination folder');
            if (is_dir($to) && !$force) throw new \RuntimeException('Destination folder exists');
            if (!is_dir($to)) mkdir($to, 0700, true);
            foreach (array_diff(scandir($from), array('.', '..')) as $name) is_dir("$from/$name") ? self::copy("$from/$name", "$to/$name", '', $force) : copy("$from/$name", "$to/$name");
            return true;
        }
        public static function delete($path) {
            if (self::$failDelete) throw new \RuntimeException('Directory locked');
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
    define('JPATH_SITE', sys_get_temp_dir() . DS . 'fc-shared-' . bin2hex(random_bytes(6)));
    mkdir(JPATH_SITE . '/images', 0700, true);

    Factory::$app = new class { public $messages = array(); public function enqueueMessage($text, $type = '') { $this->messages[] = $text; } };
    class ArrayHelper { public static function toInteger($ids) { return array_map('intval', $ids); } }
    class FCModelAdmin {
        private static $internal = false;
        public static function internalContentEvents($set) { $was = self::$internal; self::$internal = $set; return $was; }
    }
    class flexicontent_html { public static function getSiteDefaultLang() { return 'en-GB'; } }
    class FLEXIUtilities {
        public static function call_FC_Field_Func($type, $name, $args) {
            if ($type !== 'image') throw new RuntimeException('Unexpected field type');
            return (new ImageField)->$name(...$args);
        }
    }
    $method = static function ($file, $name) {
        $source = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $file));
        if (!preg_match('~\n\tpublic function ' . $name . '\(.*?\n\t\}\n~s', $source, $match)) throw new RuntimeException("Missing $name");
        return $match[0];
    };
    eval('namespace Joomla\Registry; class Registry {
        private $values;
        public function __construct($json) { $this->values = json_decode($json, true); }
        public function get($key, $default = null) { return $this->values[$key] ?? $default; }
    }');
    eval('use Joomla\CMS\Factory; use Joomla\Filesystem\Path; use Joomla\Filesystem\Folder; class ImageField { '
        . $method('plugins/flexicontent_fields/image/image.php', 'onAfterDeleteField') . '}');
    eval('class FlexicontentModelItems { public static $db; public $_db, $error, $event_before_delete = false, $event_after_delete = false;
        public function setError($error) { $this->error = $error; }
        public function __construct() { $this->_db = self::$db; }
        public function deleteItemData(array $ids) { self::$db->cleaned = $ids; }'
        . $method('admin/models/items.php', 'delete')
        . $method('admin/models/items.php', 'captureImageDeletion')
        . $method('admin/models/items.php', 'finishImageDeletion') . '}');
    eval('class SystemPlugin { private $articleImagePlans = array();
        private function _loadFcHelpersAndLanguage() {} private function _isInternalEvent() { return false; }'
        . $method('plugins/system/flexisystem/flexisystem.php', 'onContentBeforeDelete')
        . $method('plugins/system/flexisystem/flexisystem.php', 'onContentAfterDelete') . '}');
    define('JPATH_ADMINISTRATOR', JPATH_SITE);
    mkdir(JPATH_SITE . '/components/com_flexicontent/models/base', 0700, true);
    touch(JPATH_SITE . '/components/com_flexicontent/models/base/base.php');
    touch(JPATH_SITE . '/components/com_flexicontent/models/items.php');
    FlexicontentModelItems::$db = $db = new class extends PDO {
        public $cleaned = array();
        private $sql;
        public function __construct() { parent::__construct('sqlite::memory:'); }
        public function setQuery($sql) { $this->sql = str_replace('#__', '', $sql); return $this; }
        public function quoteName($value) { return '"' . $value . '"'; }
        public function loadObjectList() { return $this->query($this->sql)->fetchAll(PDO::FETCH_OBJ); }
        public function loadColumn() { return $this->query($this->sql)->fetchAll(PDO::FETCH_COLUMN); }
    };
    $db->exec("CREATE TABLE content (id INTEGER PRIMARY KEY, language TEXT);
        CREATE TABLE flexicontent_items_ext (item_id INTEGER, type_id INTEGER);
        CREATE TABLE flexicontent_fields_type_relations (field_id INTEGER, type_id INTEGER);
        CREATE TABLE flexicontent_fields (id INTEGER, label TEXT, attribs TEXT, untranslatable INTEGER, published INTEGER, field_type TEXT);
        CREATE TABLE associations (id INTEGER, context TEXT, 'key' TEXT);
        INSERT INTO flexicontent_fields_type_relations VALUES (7,1);
        INSERT INTO flexicontent_fields VALUES (7,'Photos','{}',0,1,'image');");
    $model = new FlexicontentModelItems;
    $plugin = new SystemPlugin;
    $failures = array();
    $check = static function ($condition, $message) use (&$failures) { if (!$condition) $failures[] = $message; };
    $put = static function ($item_id, $text) { @mkdir(JPATH_SITE . "/images/item_{$item_id}_field_7/original", 0700, true); file_put_contents(JPATH_SITE . "/images/item_{$item_id}_field_7/original/a.jpg", $text); };
    $see = static function ($item_id) { $file = JPATH_SITE . "/images/item_{$item_id}_field_7/original/a.jpg"; return is_file($file) ? file_get_contents($file) : ''; };
    $group = static function ($base, $usage = 1, $untranslatable = 0) use ($db) {
        $parameters = json_encode(array('image_source' => 1, 'dir' => 'images', 'of_usage' => $usage));
        $db->exec("UPDATE flexicontent_fields SET attribs = '$parameters', untranslatable = $untranslatable");
        foreach (array('en-GB', 'en-US', 'de-DE') as $offset => $language) {
            $id = $base + $offset;
            $db->exec("INSERT INTO content VALUES ($id,'$language');
                INSERT INTO flexicontent_items_ext VALUES ($id,1);
                INSERT INTO associations VALUES ($id,'com_content.item','$base')");
        }
    };
    $remove = static function ($ids) use ($db) {
        $list = implode(',', $ids);
        $db->exec("DELETE FROM content WHERE id IN ($list); DELETE FROM associations WHERE id IN ($list)");
    };

    try {
        $group(1);
        $put(1, 'shared'); $put(2, 'old own image');
        $item = (object) array('id' => 1);
        $plugin->onContentBeforeDelete('com_content.article', $item);
        $check($see(1) === 'shared' && $see(2) === 'old own image' && $see(3) === '', 'before event leaves all folders intact');
        $plugin->onContentAfterDelete('com_content.article', $item);
        $check($see(1) === 'shared' && $see(2) === 'old own image' && $db->cleaned === array(), 'failed native deletion leaves folders and data');
        $plugin->onContentBeforeDelete('com_content.article', $item);
        $remove(array(1));
        $plugin->onContentAfterDelete('com_content.article', $item);
        $check($see(1) === '' && $see(2) === 'shared' && $see(3) === 'shared' && $db->cleaned === array(1), 'native deletion uses captured associations');

        $group(11, 0, 1);
        $put(11, 'original'); $put(12, 'regional');
        $plan = $model->captureImageDeletion(array(12));
        $remove(array(12));
        $model->finishImageDeletion(array(12), $plan);
        $check($see(11) === 'original' && $see(12) === '' && $see(13) === '', 'en-US cannot replace the en-GB original');

        $group(21, 0, 1);
        $put(21, 'shared'); $put(22, 'own');
        $plan = $model->captureImageDeletion(array(22,21,23));
        $check($see(21) === 'shared' && $see(22) === 'own' && $see(23) === '', 'capturing a batch makes no changes');
        \Joomla\CMS\Table\Content::$fail = 23;
        $result = $model->delete(array(22,21,23));
        $check(!$result && $model->error === 'locked' && $db->cleaned === array(22,21) && $see(21) === '' && $see(22) === '' && $see(23) === 'shared', 'partial batch copies only to surviving translation');

        $group(31, 0);
        $put(31, 'en'); $put(32, 'de');
        $plan = $model->captureImageDeletion(array(31));
        $remove(array(31));
        $model->finishImageDeletion(array(31), $plan);
        $check($see(32) === 'de' && $see(31) === '' && $see(33) === '', 'independent images stay independent');

        $group(51);
        $put(51, 'shared');
        \Joomla\CMS\Table\Content::$fail = 51;
        $db->cleaned = array();
        $check(!$model->delete(array(51,52,53)) && $db->cleaned === array() && $see(51) === 'shared' && $see(52) === '', 'failed whole batch');
        \Joomla\CMS\Table\Content::$fail = null;
        \Joomla\CMS\Table\Content::$unchanged = 51;
        $check(!$model->delete(array(51)) && $db->cleaned === array() && $see(51) === 'shared', 'table success with article still present');
        \Joomla\CMS\Table\Content::$unchanged = null;
        $check($model->delete(array(51,52,53)) && !glob(JPATH_SITE . '/images/item_5?_*'), 'whole group deleted');

        $group(61);
        $put(61, 'alone');
        $db->exec("UPDATE flexicontent_items_ext SET type_id = 2 WHERE item_id = 62;
            UPDATE associations SET context = 'com_categories.item' WHERE id = 63");
        $plan = $model->captureImageDeletion(array(61));
        $remove(array(61));
        $model->finishImageDeletion(array(61), $plan);
        $check($see(61) === '' && $see(62) === '' && $see(63) === '' && Factory::$app->messages === array(), 'other types and contexts excluded');

        $group(41);
        $put(41, 'shared'); Folder::$fail = 'item_42_field_7';
        $plan = $model->captureImageDeletion(array(41));
        $remove(array(41));
        $model->finishImageDeletion(array(41), $plan);
        $check($see(41) === 'shared' && $see(43) === 'shared' && count(Factory::$app->messages) === 1, 'copy failure keeps the original and still tries other translations');
        $group(71);
        $put(71, 'locked'); Folder::$failDelete = true;
        $check($model->delete(array(71)) && $db->cleaned === array(71) && $see(71) === 'locked' && $see(72) === 'locked'
            && count(Factory::$app->messages) === 2, 'a failed folder removal does not interrupt database cleanup');
    } finally {
        Folder::$failDelete = false;
        Folder::delete(JPATH_SITE);
    }

    if ($failures) { fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n"); exit(1); }
    echo "Deleted item with shared images: 13 checks passed\n";
}
