<?php
/**
 * "Upload & Replace" of the file editor: an image that image fields name keeps its name, a refused or failed replacement
 * keeps the old file and tells the user, and thumbnails of the previous image are made again.
 * Runs the real save() of the file manager controller with doubles, no Joomla and no database.
 */
namespace Joomla\CMS {
    class Factory {
        public static $app, $db;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; }
    }
}
namespace Joomla\CMS\Session { class Session { public static function checkToken() { return true; } } }
namespace Joomla\CMS\Component { class ComponentHelper { public static function getParams($name) { return new \Joomla\Registry\Registry(array('upload_extensions' => 'jpg,jpeg,png,pdf')); } } }
namespace Joomla\CMS\Language {
    class Text { public static function _($key) { return $key; } public static function sprintf($key, ...$args) { return $key . ' ' . implode(' ', $args); } }
}
namespace Joomla\Registry {
    class Registry {
        private $data;
        public function __construct($data = array()) { $this->data = is_string($data) ? (array) json_decode($data, true) : $data; }
        public function get($name, $default = null) { return $this->data[$name] ?? $default; }
    }
}
namespace {
    use Joomla\CMS\Factory;
    use Joomla\CMS\Language\Text;

    error_reporting(E_ALL);
    define('DS', DIRECTORY_SEPARATOR);
    define('JPATH_SITE', sys_get_temp_dir() . DS . 'fc-replace-' . bin2hex(random_bytes(6)));
    define('COM_FLEXICONTENT_FILEPATH', JPATH_SITE . '/uploads');
    define('COM_FLEXICONTENT_MEDIAPATH', JPATH_SITE . '/medias');
    foreach (array('', '/uploads', '/medias', '/components', '/components/com_flexicontent', '/components/com_flexicontent/classes', '/components/com_flexicontent/classes/helpers') as $folder) mkdir(JPATH_SITE . $folder, 0700);
    file_put_contents(JPATH_SITE . '/components/com_flexicontent/classes/helpers/fileeditor.php', '<?php');

    function source($path) { return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $path)); }
    function method($source, $name) {
        $start = strpos($source, 'function ' . $name . '(');
        return $start === false ? '' : substr($source, $start, strpos($source, "\n\t}", $start) - $start + 3);
    }

    /** The two queries of the usage check: the LIKE pattern is read back as a plain text */
    class DbDouble {
        public $values = array(), $versions = array(); private $sql = '';
        public function quote($text, $escape = true) { return "'" . $text . "'"; }
        public function escape($text, $extra = false) { return $text; }
        public function setQuery($sql) { $this->sql = $sql; return $this; }
        public function loadObjectList() {
            return array((object) array('id' => 5, 'attribs' => '{"image_source":"1","target_dir":"1"}'), (object) array('id' => 7, 'attribs' => '{"image_source":"0","target_dir":"1"}'));
        }
        public function loadResult() {
            if (strpos($this->sql, 'field_id IN (7)') === false) throw new LogicException('Fields: ' . $this->sql);
            preg_match("/value = '(.*?)' OR value LIKE '%(.*)%'\)$/", $this->sql, $m);
            foreach (strpos($this->sql, '_items_versions') ? $this->versions : $this->values as $value) if ($value === $m[1] || strpos($value, $m[2]) !== false) return 1;
            return null;
        }
    }
    class flexicontent_fileeditor {
        public static function visible() { return true; }
        public static function filterCustomPost() { return array(); }
        public static function downloadName($title, $name) { return $name; }
    }
    class flexicontent_html {

        public static function dataFilter($value) { return $value; }
    }
    eval('class flexicontent_upload { public static $shared = false;'
        . 'static function getExt($name) { return pathinfo((string) $name, PATHINFO_EXTENSION); }'
        . 'static function hasLocalFileReference() { return self::$shared; }'
        . (($used = method(source('site/classes/helpers/upload.php'), 'isImageFieldValue')) ? 'static ' . $used : '') . '}');

    class InputDouble {
        public $data = array(), $post, $files;
        public function get($name, $default = null, $filter = '') { return $this->data[$name] ?? $default; }
        public function getCmd($name, $default = '') { return $this->data[$name] ?? $default; }
        public function getInt($name, $default = 0) { return (int) ($this->data[$name] ?? $default); }
        public function set($name, $value) { $this->data[$name] = $value; }
    }
    class ModelDouble {
        public $record, $stored, $fail = '';
        public function setId($id) {} public function getItem() { return $this->record; } public function canEdit() { return true; } public function canEditState() { return true; }
        public function checkin() {} public function getError() { return ''; } public function get($name) { return $this->record->id; }
        public function store($data) { if ($this->fail === 'throw') throw new RuntimeException('database'); if ($this->fail) return false; $this->stored = $data; return true; }
    }
    $controller = source('admin/controllers/filemanager.php');
    eval('namespace Fixture; use Joomla\CMS\Factory; use Joomla\CMS\Language\Text; use Joomla\Database\DatabaseInterface; use flexicontent_fileeditor, flexicontent_upload, flexicontent_html, Throwable, Exception;
        class Files { public $task = "apply", $input, $runMode, $model, $_NAME = "FILE", $record_name = "file", $returnURL = "", $refererURL = "", $refuse = "", $aborted = ""; protected $replacementName = "";
        function getModel($name) { return $this->model; } function _cleanCache() {} function setRedirect($link) {} function setError($text) {} function setMessage($text) {} function getError() { return ""; }
        function _abortFileSave($app, $message, $status = "") { $this->aborted = $message; return false; }
        function _getSafeLocalFilePath($root, $name) { return $root . "/" . $name; }
        /** Stores the upload like the real task: the name that save() asks for, otherwise the first free name */
        function upload($Fobj, &$messages) {
            $file = $this->input->files->get("file_replacement"); $messages = array();
            if ($this->refuse) { $messages[] = array("error" => $this->refuse); return 0; }
            $name = $this->replacementName ?: $file["name"]; if (file_exists(COM_FLEXICONTENT_FILEPATH . "/" . $name)) return 0;
            file_put_contents(COM_FLEXICONTENT_FILEPATH . "/" . $name, "new"); $Fobj->filename = $name; $Fobj->secure = 1; return $Fobj->id; }
        ' . 'public ' . method($controller, 'save') . '}');

    $app = Factory::$app = new class { public $messages = array();
        public function getIdentity() { return new class { public $id = 3; public function authorise() { return true; } }; }
        public function getDispatcher() { return null; } public function triggerEvent() {} public function setHeader() {} public function enqueueMessage($text, $type = '') { $this->messages[] = $type . ':' . $text; } };
    $db = Factory::$db = new DbDouble;
    $uploads = static function () { $list = array(); foreach (glob(COM_FLEXICONTENT_FILEPATH . '/*') as $file) $list[basename($file)] = file_get_contents($file); return $list; };

    // Replaces a file; returns the files of the folder, the stored name and the message of a refusal
    $replace = static function ($old, $new, array $options = array()) use ($app, $uploads) {
        array_map('unlink', glob(COM_FLEXICONTENT_FILEPATH . '/*')); file_put_contents(COM_FLEXICONTENT_FILEPATH . '/' . $old, 'old');
        $app->messages = array();
        $files = new Fixture\Files; $files->model = new ModelDouble; $files->input = new InputDouble;
        $files->model->record = (object) array('id' => 9, 'filename' => $old, 'filename_original' => $old, 'url' => 0, 'secure' => 1, 'published' => 1, 'uploaded_by' => 3, 'uploaded' => '', 'access' => 1, 'language' => '*', 'stamp' => 1, 'hits' => 0);
        $files->input->post = new class { public function getArray() { return array('id' => 9, 'url' => 0, 'secure' => 1, 'description' => '', 'hits' => 0, 'stamp' => 1, 'access' => 1); } };
        $files->input->files = new class($new) { public $name; public function __construct($name) { $this->name = $name; } public function get() { return array('name' => $this->name, 'error' => 0); } };
        $files->refuse = $options['refuse'] ?? ''; $files->model->fail = $options['fail'] ?? '';
        try { $files->save(); } catch (RuntimeException $e) { $files->aborted = $e->getMessage(); }
        return array($uploads(), $files->model->stored['filename'] ?? null, $files->aborted, implode(' ', $app->messages));
    };
    $failures = array();
    $check = static function ($condition, $message) use (&$failures) { if (!$condition) $failures[] = $message; };

    try {
        $value = serialize(array('originalname' => 'old.jpg', 'alt' => 'x'));

        list($files, $name, $error) = $replace('old.jpg', 'new.jpg');
        $check($files === array('new.jpg' => 'new') && $name === 'new.jpg' && !$error, 'a file that no image field names gets the name of the upload');

        foreach (array('values', 'versions') as $where) {
            $db->values = $db->versions = array(); $db->$where = array($value);
            list($files, $name) = $replace('old.jpg', 'new.JPEG');
            $check($files === array('old.jpg' => 'new') && $name === 'old.jpg', 'an image that items name keeps its name (' . $where . ')');
            list($files, $name, $error) = $replace('old.jpg', 'new.png');
            $check($files === array('old.jpg' => 'old') && $name === null && strpos($error, 'FLEXI_FILE_REPLACE_IMAGE_SAME_TYPE jpg') === 0, 'another type is refused, the old image stays (' . $where . ')');
        }
        $db->values = array('old.jpg'); $db->versions = array();
        list(, $name) = $replace('old.jpg', 'new.jpg');
        $check($name === 'old.jpg', 'a value that is the file name alone counts');

        $db->values = array(serialize(array('originalname' => 'very-old.jpg')));
        list(, $name) = $replace('old.jpg', 'new.jpg');
        $check($name === 'new.jpg', 'a longer name is another file');

        $db->values = array();
        list($files, $name, $error, $messages) = $replace('old.pdf', 'bad.xyz', array('refuse' => 'FLEXI_WARNFILETYPE'));
        $check($files === array('old.pdf' => 'old') && $name === null && $error === 'FLEXI_WARNFILETYPE' && strpos($messages, 'SAVED') === false, 'a refused upload is an error, not "saved"');

        list($files, , $error) = $replace('old.pdf', 'new.xyz');
        $check($files === array('old.pdf' => 'old') && $error, 'a type that the save refuses leaves the old file');

        foreach (array('false', 'throw') as $fail) {
            list($files) = $replace('old.pdf', 'new.pdf', array('fail' => $fail));
            $check($files === array('old.pdf' => 'old'), 'a record that is not stored leaves the old file (' . $fail . ')');
        }

        $check(strpos($controller, '$custom_filename = $Fobj && $this->replacementName !== \'\' ? $this->replacementName : $custom_filename;') !== false, 'the upload uses the kept name');

        // Thumbnails that are older than the original are made again, once
        $image = source('plugins/flexicontent_fields/image/image.php');
        eval('class Thumbs { ' . implode(' ', array_map(static function ($name) use ($image) { return ($code = method($image, $name)) ? 'public static ' . $code : ''; }, array('isThumbnailOutdated', 'thumbnailFits', 'generateThumbnailOnce'))) . '}');
        $thumb = JPATH_SITE . '/medias/s_old.png'; $renders = 0;
        $write = static function () use ($thumb, &$renders) { $renders++; return imagepng(imagecreatetruecolor(32, 32), $thumb); };
        $geometry = array(1, 100, 100, 32, 32); $now = time();
        $write(); touch($thumb, $now - 100); $renders = 0;
        Thumbs::generateThumbnailOnce($thumb, JPATH_SITE, $geometry, $write, $now - 200);
        $check($renders === 0, 'a thumbnail that is newer than the original stays');
        Thumbs::generateThumbnailOnce($thumb, JPATH_SITE, $geometry, $write, $now - 50); clearstatcache();
        Thumbs::generateThumbnailOnce($thumb, JPATH_SITE, $geometry, $write, $now - 50);
        $check($renders === 1, 'a thumbnail of the previous image is made again, once');
        $check(strpos(method($image, 'rebuildThumbs'), '$original_time <= time() ? $original_time : 0') !== false, 'an original from the future does not renew the thumbnails on each view');
    } finally {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(JPATH_SITE, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $path) $path->isDir() ? rmdir($path) : unlink($path);
        rmdir(JPATH_SITE);
    }

    if ($failures) { fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n"); exit(1); }
    echo "Replaced files of the file manager: 16 checks passed\n";
}
