<?php
/**
 * Follow-up review fixes: import folders, content author check, file ids posted to file fields, values an item
 * supplies for module parameters, LESS configuration values, placeholder values inside administrator SQL, and the
 * places where a one-line check or encoding was added. Runs the real methods with doubles; no Joomla, no database.
 */
namespace Joomla\CMS {
    class Factory {
        public static $app, $db;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($service) { return Factory::$db; } }; }
    }
}
namespace Joomla\CMS\Language {
    class Text {
        public static function _($key) { return $key; }
    }
}
namespace Joomla\CMS\Toolbar {
    class ToolbarHelper {
        public static $tasks = [];
        public static function __callStatic($name, $args) { self::$tasks[] = $args[0]; }
    }
}
namespace Joomla\Database {
    interface DatabaseInterface {}
}
namespace Joomla\Registry {
    class Registry {
        private $data;
        public function __construct($data = array()) { $this->data = (array) $data; }
        public function get($name, $default = null) { return isset($this->data[$name]) ? $this->data[$name] : $default; }
    }
}
namespace {
    define('_JEXEC', 1);
    define('JPATH_SITE', dirname(__DIR__));
    $root = JPATH_SITE;

    $checks = 0;
    $failures = array();
    $check = function ($condition, $message) use (&$checks, &$failures) {
        $checks++;
        if (!$condition) $failures[] = $message;
    };
    function methodSource($source, $name) {
        $start = strpos($source, 'function ' . $name . '(');
        $method = ''; $depth = 0; $opened = false;
        foreach (token_get_all('<?php ' . substr($source, $start)) as $token) {
            if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
            $method .= is_array($token) ? $token[1] : $token;
            if ($token === '{') { ++$depth; $opened = true; }
            if ($token === '}' && --$depth === 0 && $opened) break;
        }
        return $method;
    }
    function source($path) { return str_replace("\r\n", "\n", file_get_contents(JPATH_SITE . '/' . $path)); }

    final class UserDouble {
        public $id, $guest, $rights, $categories, $levels;
        public function __construct($id, array $rights = array(), array $categories = array(), array $levels = array(1)) {
            $this->id = $id; $this->guest = !$id; $this->rights = $rights; $this->categories = $categories; $this->levels = $levels;
        }
        public function authorise($action, $asset = null) { return in_array($action . '@' . $asset, $this->rights, true); }
        public function getAuthorisedCategories($extension, $action) { return isset($this->categories[$action]) ? $this->categories[$action] : array(); }
        public function getAuthorisedViewLevels() { return $this->levels; }
    }
    // Answers the three queries of canAssignFileToField() from arrays and records every statement
    final class DbDouble implements \Joomla\Database\DatabaseInterface {
        public $relations = array(), $versions = array(), $files = array(), $attribs = array(), $items = array(), $log = array();
        private $sql;
        public function quote($value) { return "'" . str_replace("'", "''", (string) $value) . "'"; }
        public function escape($value) { return addslashes((string) $value); }
        public function setQuery($sql, $offset = 0, $limit = 0) { $this->sql = (string) $sql; $this->log[] = $this->sql; return $this; }
        public function loadResult() {
            if (preg_match("/^SELECT 1 FROM #__flexicontent_(fields_item_relations|items_versions) WHERE field_id = (\d+) AND item_id = (\d+) AND value = '(\d+)'$/", $this->sql, $m)) {
                foreach ($m[1] === 'items_versions' ? $this->versions : $this->relations as $r) if ($r[0] == $m[2] && $r[1] == $m[3] && $r[2] == $m[4]) return 1;
                return null;
            }
            if (preg_match('/^SELECT uploaded_by FROM #__flexicontent_files WHERE id = (\d+)$/', $this->sql, $m)) {
                return isset($this->files[$m[1]]) ? $this->files[$m[1]] : null;
            }
            if (preg_match('/^SELECT attribs FROM #__flexicontent_files WHERE id = (\d+)$/', $this->sql, $m)) {
                return isset($this->files[$m[1]]) ? ($this->attribs[$m[1]] ?? '') : null;
            }
            throw new \RuntimeException('Unexpected scalar query: ' . $this->sql);
        }
        public function loadObjectList() {
            $rows = [];
            if (preg_match("/rel\.field_id = (\d+) AND rel\.value = '(\d+)' AND c\.access IN \(([\d,]+)\) AND \(c\.state IN \(1, -5\) OR \(c\.created_by = (\d+) AND c\.created_by > 0\)\)$/", $this->sql, $m)) {
                foreach ($this->relations as $r) {
                    if ($r[0] != $m[1] || $r[2] != $m[2] || !isset($this->items[$r[1]])) continue;
                    $item = $this->items[$r[1]];
                    if (in_array($item['access'], explode(',', $m[3])) && (in_array($item['state'], array(1, -5)) || ($item['created_by'] == $m[4] && $m[4] > 0))) $rows[] = (object) ($item + ['id' => $r[1]]);
                }
                return $rows;
            }
            throw new \RuntimeException('Unexpected query: ' . $this->sql);
        }
    }
    \Joomla\CMS\Factory::$db = $db = new DbDouble;
    \Joomla\CMS\Factory::$app = $app = new class {
        public $identity, $session;
        public function __construct() { $this->session = new class { public $id = 'session-a'; public function getId() { return $this->id; } }; }
        public function getIdentity() { return $this->identity; }
        public function getSession() { return $this->session; }
        public function get($name, $default = null) { return $name === 'secret' ? 'test-secret' : $default; }
    };

    require $root . '/site/classes/helpers/security.php';

    // 1. Import folders: site-relative, existing, inside the site
    $check(flexicontent_security::siteRelativeFolder('') === '', 'folder: empty means the site root');
    $check(flexicontent_security::siteRelativeFolder('/site/classes/') === 'site/classes', 'folder: separators around the path are dropped');
    $check(flexicontent_security::siteRelativeFolder('site\\classes\\helpers') === 'site/classes/helpers', 'folder: backslashes are accepted');
    foreach (array('..', '../outside', 'site/../..', 'site/./classes', 'site/../../etc', 'C:/Windows', 'file:///etc', "site\0", 'no-such-folder-here', 'README.md', array('site')) as $folder) {
        $check(flexicontent_security::siteRelativeFolder($folder) === false, 'folder is refused: ' . json_encode($folder));
    }
    $import = source('admin/controllers/import.php');
    $check(substr_count($import, 'flexicontent_security::siteRelativeFolder($jinput->get(') === 2 && strpos($import, "\$jinput->get('media_folder', '', 'string');") === false,
        'import: both folders of the request go through the check');

    // 2. Content author
    $check(!flexicontent_security::isContentAuthor(null) && !flexicontent_security::isContentAuthor(new UserDouble(0, array('core.create@com_flexicontent'))), 'author: a guest is not one');
    $check(!flexicontent_security::isContentAuthor(new UserDouble(9)), 'author: a login alone is not enough');
    $check(flexicontent_security::isContentAuthor(new UserDouble(9, array('core.edit.own@com_flexicontent'))), 'author: a component level right counts');
    $check(flexicontent_security::isContentAuthor(new UserDouble(9, array(), array('core.create' => array(4)))), 'author: a right in one category counts');
    foreach (array('admin/views/itemelement/view.html.php', 'admin/views/fccategoryelement/view.html.php') as $view) {
        $check(strpos(source($view), "if (!\$isAdmin && !flexicontent_security::isContentAuthor(\$user))") !== false, 'picker requires a content author on the site: ' . $view);
    }

    // 3. A posted file id
    $db->files = array(50 => 31, 51 => 77, 52 => 0);
    $db->items = array(200 => array('access' => 1, 'state' => 1, 'created_by' => 77), 201 => array('access' => 3, 'state' => 1, 'created_by' => 77),
        202 => array('access' => 1, 'state' => 0, 'created_by' => 77), 203 => array('access' => 1, 'state' => 0, 'created_by' => 31));
    $author  = new UserDouble(31, ['core.edit.own@com_content.article.203']);
    $manager = new UserDouble(34, array('flexicontent.viewallfiles@com_flexicontent'));
    $assign  = function ($file_id, $item_id, $user, array $relations = array(), $field_id = 7) use ($db) { $db->relations = $relations; return flexicontent_security::canAssignFileToField($field_id, $file_id, $item_id, $user); };
    $check($assign(50, 0, $author), 'file id: own upload is accepted for a new item');
    $check(!$assign(51, 0, $author), 'file id: a file of another uploader is refused');
    $check(!$assign(51, 100, $author), 'file id: also for an existing item that does not have it');
    $check($assign(51, 100, $author, array(array(7, 100, 51))), 'file id: a file that is already a value of the field in the item is kept');
    $check(!$assign(51, 100, $author, array(array(8, 100, 51))), 'file id: a value of another field of the item does not count');
    $db->versions = array(array(7, 100, 51));
    $check($assign(51, 100, $author) && !$assign(51, 101, $author) && !$assign(51, 100, $author, array(), 8) && !$assign(51, 0, $author),
        'file id: a file in a version of the item (a change that waits for approval) is kept, for that item and field only');
    $db->versions = array();
    $check($assign(51, 0, $manager), 'file id: users who may view all files can assign any file');
    $check(!$assign(999, 0, $author) && !$assign(0, 0, $manager) && !$assign('51 OR 1=1', 0, $author), 'file id: missing files and ids that are not numbers are refused');
    $check($assign(51, 0, $author, array(array(7, 200, 51))), 'file id: a file the field offers in a published item the user may view is accepted');
    $check(!$assign(51, 0, $author, array(array(7, 201, 51))), 'file id: not when that item has an access level the user lacks');
    $check(!$assign(51, 0, $author, array(array(7, 202, 51))), 'file id: not when that item is unpublished and of another user');
    $check($assign(51, 0, $author, array(array(7, 203, 51))), 'file id: an unpublished item of the user counts');
    $check(!$assign(52, 0, new UserDouble(0)) && !$assign(51, 0, new UserDouble(0)), 'file id: guests do not own unclaimed uploads');
    // A guest's own upload carries the marker of the guest's session (upload task)
    $db->attribs[52] = json_encode(array('guest_upload' => flexicontent_security::guestUploadMarker($app)));
    $check($assign(52, 0, new UserDouble(0)), 'file id: a guest may use an upload of the same session');
    $app->session->id = 'session-b';
    $check(!$assign(52, 0, new UserDouble(0)), 'file id: not the upload of another guest session');
    $app->session->id = 'session-a';
    $check(!$assign(52, 0, new UserDouble(9)), 'file id: the session marker makes no file the own upload of a logged-in user');
    $db->attribs[51] = $db->attribs[52];
    $check(!$assign(51, 0, new UserDouble(0)), 'file id: the marker does not count on a file that has an uploader');
    unset($db->attribs[51]);
    foreach (array('{"guest_upload":"' . str_repeat('0', 64) . '"}', '{"guest_upload":["x"]}', 'not json', '') as $forged) {
        $db->attribs[52] = $forged;
        $check(!$assign(52, 0, new UserDouble(0)), 'file id: a forged or broken marker is refused: ' . $forged);
    }
    unset($db->attribs[52]);
    // methodSource() stops early in upload() (interpolated strings), so search the file from the start of the method
    $fm_source = source('admin/controllers/filemanager.php');
    $up_start  = strpos($fm_source, 'function upload($Fobj');
    $marker_at = strpos($fm_source, "\$fileObj->attribs = json_encode(array('guest_upload' => flexicontent_security::guestUploadMarker(\$app)));", $up_start);
    $check($up_start !== false && $marker_at !== false && $marker_at > strpos($fm_source, 'filterCustomPost(', $up_start)
        && $marker_at < strpos($fm_source, '$db->insertObject(', $up_start),
        'upload: a guest upload gets the session marker after the posted properties and before the insert');
    $rules_source = methodSource(source('admin/models/flexicontent.php'), '_createComponentRules');
    $check(preg_match("/\\\$grant_to_all = array\(([^)]*)\);/", $rules_source, $all_rights) === 1 && strpos($all_rights[1], 'file') === false
        && strpos($rules_source, "\$grant_to_registered = array('flexicontent.uploadfiles', 'flexicontent.editownfile', 'flexicontent.publishownfile', 'flexicontent.deleteownfile');") !== false
        && strpos($rules_source, "\$flexi_rules[\$_name][2] = 1;") !== false, 'install: file rights go to Registered only, guests cannot upload unless a site allows it');
    $check(strpos(methodSource(source('admin/models/filemanager.php'), '_buildContentWhere'), "'a.attribs LIKE ' . \$this->_db->Quote('%\"guest_upload\":\"' . flexicontent_security::guestUploadMarker(\$app) . '\"%')") !== false,
        'file list: a guest sees only the uploads of the session');
    $db->items[200]['publish_up'] = '2099-01-01 00:00:00';
    $check(!$assign(51, 0, $author, array(array(7, 200, 51))), 'file id: a scheduled source is outside the publication window');
    $check(!$assign(51, 0, new UserDouble(31), array(array(7, 203, 51))), 'file id: ownership alone does not make an unpublished source visible');
    $check(!$assign(51, 0, null), 'file id: no user, no file');
    foreach (array('plugins/flexicontent_fields/file/file.php', 'plugins/flexicontent_fields/mediafile/mediafile.php') as $plugin) {
        $check(substr_count(methodSource(source($plugin), 'onBeforeSaveField'), 'flexicontent_security::canAssignFileToField($field->id, ') === 3, 'all three ways to post a file id are checked: ' . $plugin);
    }

    // 4. Load module field
    $loadmodule = source('plugins/flexicontent_fields/fcloadmodule/fcloadmodule.php');
    preg_match('/protected static \$unsafe_mod_params = [^;]+;/', $loadmodule, $unsafe);
    eval('final class LoadModuleFixture { public static $field_types = array("fcloadmodule"); ' . $unsafe[0]
        . ' public static ' . methodSource($loadmodule, 'isItemModuleParam') . ' public static ' . methodSource($loadmodule, 'cleanItemModuleParamValue')
        . ' public ' . methodSource($loadmodule, 'onBeforeSaveField') . ' }');
    foreach (array('php_rule', 'ENABLE_PHP_RULE', 'dynamic_catids', 'layout', 'Layout', 'a b', 'a[b]', '', null, array('x')) as $name) {
        $check(!LoadModuleFixture::isItemModuleParam($name), 'module parameter is never set per item: ' . json_encode($name));
    }
    $check(LoadModuleFixture::isItemModuleParam('more_title') && LoadModuleFixture::isItemModuleParam('catids'), 'ordinary module parameters can be set per item');
    $check(LoadModuleFixture::cleanItemModuleParamValue('Plain text 12, ok') === 'Plain text 12, ok', 'module value: plain text is unchanged');
    $clean = LoadModuleFixture::cleanItemModuleParamValue("<b>x</b>\" onload=\"a`b\\c\r\nd'e</script>");
    $check(is_string($clean) && !preg_match('/[<>"`\\\\\'\r\n]/', $clean) && strpos($clean, 'onload=a') !== false, 'module value: markup, quotes, backslashes and line breaks are removed');
    $check(LoadModuleFixture::cleanItemModuleParamValue(array('1) OR (1')) === null && LoadModuleFixture::cleanItemModuleParamValue(null) === null, 'module value: a list is not a value');
    $check(mb_strlen(LoadModuleFixture::cleanItemModuleParamValue(str_repeat('é', 3000)), 'UTF-8') === 1000, 'module value: the length is limited');
    $field = (object) array('field_type' => 'fcloadmodule', 'parameters' => new \Joomla\Registry\Registry(array('mod_params' => "Title !! more_title %% Rule !! php_rule %% On !! enable_php_rule\n%% Cats!!catids %% Bad !! a b")));
    $post = array(array('more_title' => '<i>More</i> "news"', 'php_rule' => 'return true;', 'enable_php_rule' => '1', 'catids' => array('1) OR (1'), 'other' => 'x', 'a b' => 'y'));
    $file = null; $item = new stdClass;
    (new LoadModuleFixture)->onBeforeSaveField($field, $post, $file, $item);
    $check($post === array(array('more_title' => 'More news')), 'module values: only offered names are stored, as plain text: ' . json_encode($post));
    $check(substr_count($loadmodule, 'if (!static::isItemModuleParam($param_name)) continue;') === 2 && strpos($loadmodule, 'static::cleanItemModuleParamValue($value[$param_name])') !== false,
        'module values: the form and the display apply the same rule to stored values');

    // 5. LESS configuration values
    $system = source('plugins/system/flexisystem/flexisystem.php');
    eval('final class LessFixture { public ' . methodSource($system, '_cleanLessValue') . ' }');
    $less = new LessFixture;
    $fieldDouble = function (array $attributes) { return new class($attributes) { private $a; public function __construct($a) { $this->a = $a; } public function getAttribute($name) { return isset($this->a[$name]) ? $this->a[$name] : ''; } }; };
    $number = $fieldDouble(array('type' => 'number', 'default' => '36', 'min' => '20', 'max' => '80'));
    $check($less->_cleanLessValue('40', $number) === '40' && $less->_cleanLessValue(' 44 ', $number) === '44', 'less: a number inside the range is kept');
    $check($less->_cleanLessValue('5', $number) === '20' && $less->_cleanLessValue('900', $number) === '80', 'less: a number is moved into the range of the field');
    foreach (array('36; @import (inline) "../../../../configuration.php"', '36;} body{x:y', 'data-uri("x")', '', 'abc', array('36')) as $value) {
        $check($less->_cleanLessValue($value, $number) === '36', 'less: the default replaces an unusable number: ' . json_encode($value));
    }
    $text = $fieldDouble(array('type' => 'text', 'default' => ''));
    foreach (array('#fff', '#A1B2C3', '12px', '1.5em', '50%', 'inherit', 'sans-serif') as $value) {
        $check($less->_cleanLessValue($value, $text) === $value, 'less: plain value is kept: ' . $value);
    }
    foreach (array('red; @import "x"', '~"x"', 'e("x")', 'url(x)', '@other', "a\nb", '{x}', 'data-uri(a.png)') as $value) {
        $check($less->_cleanLessValue($value, $text) === null, 'less: value is left out: ' . json_encode($value));
    }
    $check(strpos($system, "\$v = \$this->_cleanLessValue(\$v, \$field);") !== false && strpos($system, "\$less_data .= '@' . \$field->fieldname . ': ' . \$v . \";\\n\";") !== false, 'less: every written value goes through the check');
    $check(strpos($system, "if (!\$config_xml || !preg_match('/^[A-Za-z0-9_]+\$/D', (string) \$i) || isset(\$config_fields[(string) \$i])) {") !== false, 'configuration: layout parameters do not replace component options');
    // A name with a dot is a path for the registry: "name." and ".name" reach the option "name" without being equal to it
    foreach (array('subcat_pretext', 'iflayout_width', 'a1_B') as $key) $check(preg_match('/^[A-Za-z0-9_]+$/D', $key) === 1, 'configuration: plain layout parameter name is refused: ' . $key);
    foreach (array('subcat_pretext.', '.subcat_pretext', 'a.b', 'a b', "a\n", '', 'a-b', 'a[b]') as $key) $check(preg_match('/^[A-Za-z0-9_]+$/D', $key) !== 1, 'configuration: name that is not plain is accepted: ' . json_encode($key));
    $check(strpos(source('admin/models/type.php'), "if (!preg_match('/^[A-Za-z0-9_]+\$/D', (string) \$i))") !== false, 'type form: the layout parameters have plain names too');
    $check(strpos($system, "preg_match('/^(?:[A-Za-z0-9_-]+:)?[A-Za-z0-9_-]+\$/D', \$layout)") !== false, 'module save: the layout name is a plain name');
    $check(substr_count($system, '!$this->_canSaveModulePhpRule($table, $isNew)') === 2, 'module save: the PHP rule is checked again after the layout parameters are merged');

    // 6. The record that com_content authorised is the one that is saved
    $check(strpos($system, '$item->id = $_id;') === false, 'article save: the record is never pointed at the request id');
    $check(strpos($system, "if (\$_id && Factory::getApplication()->isClient('site') && !empty(\$item->id) && (int) \$item->id === \$_id) {") !== false, 'article save: a_id is used only on the site and only when it is the id of the record');
    $check(strpos($system, "if (Factory::getApplication()->isClient('site') && Factory::getApplication()->input->getInt('a_id', 0)) {") !== false, 'article form: a_id is used only on the site');

    // 7. Placeholder values inside administrator SQL
    $fields = source('site/classes/flexicontent.fields.php');
    eval('final class ReplaceFixture { static ' . methodSource($fields, 'doQueryReplacements') . ' }
        final class flexicontent_html { public static function getUserCurrentLang($short = true) { return $short ? "en" : "en-GB"; } }');
    $replace = function ($query, $item, $field = null, $sql = true) { $item_pros = true; $cache = null; return ReplaceFixture::doQueryReplacements($query, $field, $item, $item_pros, $cache, $sql); };
    $item = (object) array('id' => 12, 'title' => "O'Brien\\", 'language' => "en-GB' OR '1'='1", 'list' => array('x'), 'catid' => 4);
    $check($replace("SELECT id FROM t WHERE c = {item->catid} AND lang = '{item->language}' AND t LIKE '%{item->title}%'", $item)
        === "SELECT id FROM t WHERE c = 4 AND lang = 'en-GB\\' OR \\'1\\'=\\'1' AND t LIKE '%O\\'Brien\\\\%'", 'sql placeholders: item values are escaped');
    $check($replace('x = {item->list} y = {item->missing} z = {item->id}', $item) === 'x =  y =  z = 12', 'sql placeholders: lists and missing properties give an empty value');
    $check($replace("f = '{field->name}'", $item, (object) array('name' => "a'b")) === "f = ' a\\'b'", 'sql placeholders: field values are escaped, with the space they always had');
    $check($replace('<b>{item->title}</b>', $item, null, false) === "<b>O'Brien\\</b>", 'html templates: values are not SQL-escaped');
    $check(strpos($fields, 'eval (') === false || strpos(methodSource($fields, 'doQueryReplacements'), 'eval') === false, 'placeholders are replaced without eval');

    // 7b. The value group clause of a cascaded field in SQL mode goes only where the query of the administrator has the
    //     marker. Marker text inside an item value stays data, and the clause (values of the request) is not scanned again
    eval('final class SqlModeFixture { static ' . methodSource($fields, 'doQueryReplacements') . ' static ' . methodSource($fields, 'sqlModeQuery') . ' }');
    $sqlMode = function ($query, $clause, $item) { $field = null; $item_pros = true; $cache = null; return SqlModeFixture::sqlModeQuery($query, $clause, $field, $item, $item_pros, $cache); };
    $clause  = "grp IN ('a','b')";
    $marked  = (object) array('id' => 12, 'title' => 'x _valgrp_in_ y _VALGRP_IN_');
    $built   = $sqlMode("SELECT id AS value, title AS text, grp AS valgrp FROM t WHERE note = '{item->title}' AND _valgrp_in_", $clause, $marked);
    $check($built === "SELECT id AS value, title AS text, grp AS valgrp FROM t WHERE note = 'x _valgrp_in_ y _VALGRP_IN_' AND grp IN ('a','b')",
        'value groups: marker text inside an item value is not replaced by the clause');
    $check(substr_count($built, $clause) === 1, 'value groups: the clause is placed once, at the marker of the query');
    $check($sqlMode('SELECT 1 FROM t WHERE _VALGRP_IN_ AND id = {item->id}', $clause, $marked) === "SELECT 1 FROM t WHERE grp IN ('a','b') AND id = 12", 'value groups: the marker of the query is found in any letter case');
    $check($sqlMode('SELECT 1 FROM t WHERE _valgrp_in_', '', $marked) === 'SELECT 1 FROM t WHERE  1 ', 'value groups: without a clause the marker becomes a true condition');
    $check($sqlMode('SELECT 1 FROM t WHERE _valgrp_in_', "grp IN ('{item->id}','{item->title}')", $marked) === "SELECT 1 FROM t WHERE grp IN ('{item->id}','{item->title}')",
        'value groups: placeholders inside the values of the request are not replaced');
    $check($sqlMode('', $clause, $marked) === '', 'value groups: no query, no statement');
    $check(strpos(methodSource($fields, 'indexedField_getElements'), 'FlexicontentFields::sqlModeQuery(') !== false
        && strpos(methodSource($fields, 'indexedField_getElements'), "str_ireplace('_valgrp_in_'") === false, 'value groups: the field elements use that method');

    // 8. One-line checks and encodings
    $check(strpos(source('site/views/tags/view.html.php'), "\$curr_url   = htmlspecialchars(\$_SERVER['REQUEST_URI'], ENT_QUOTES, 'UTF-8');") !== false, 'tags view: the request URI is encoded');
    $check(strpos(source('plugins/flexicontent_fields/image/tmpl/value_gallery_jce_mediabox.php'), "' title=\"' . \$title_attr . '\">") !== false, 'image field, MediaBox layout: the title is a quoted attribute');
    $check(strpos(source('site/views/category/view.feed.php'), "alt=\"'.\$_title_attr.'\" title=\"'.\$_title_attr.'\"") !== false, 'category feed: the title is encoded inside the image attributes');
    $controller = source('site/controller.php');
    $check(strpos($controller, 'hash_equals($cart->token, $cart_token)') !== false && strpos($controller, '$cart_token==$cart->token') === false, 'download cart: the token is compared as a real token');
    $check(strpos(source('site/models/item.php'), "\$isOwner = (int) \$user->get('id') > 0 && (int) \$this->_record->created_by === (int) \$user->get('id');") !== false, 'item view: a guest owns nothing');
    $model = source('admin/models/parentclassitem.php');
    $check(strpos($model, "ugm.group_id IN (' . implode(',', \$_group_ids) . ')'") !== false && strpos($model, "implode(',', \$nConf->{\$ugrps[\$ntype]})") === false, 'notifications: group ids reach the query as integers');
    $check(strpos($model, "unset(\$data['notify_owner']);") !== false && strpos($model, "unset(\$data['notify']);") !== false, 'item save: notify requests are dropped when the form may not offer them');
    $check(strpos(source('admin/controllers/items.raw.php'), "\$query->where(\$db->quoteName('f.uploaded_by') . ' = ' . (int) \$user->id);") !== false, 'file search: other uploaders are listed only for users who may view all files');
    $check(strpos(source('plugins/flexicontent_fields/comments/comments.php'), "preg_match('/^[A-Za-z0-9-]+\$/D', \$forum_shortname)") !== false, 'comments: the Disqus shortname is a host name label');
    $list = source('admin/models/base/baselist.php');
    $check(strpos($list, "isClient('site') && property_exists(\$table, \$this->state_col ?? '') && !\$user->authorise('core.manage', 'com_flexicontent')") !== false, 'record lists on the site: published or own records only');
    $check(strpos($list, '|| preg_match(\'/(?:^|\.)(?:password|otpKey|otep|authProvider|params)$/i\', $filter_order)') !== false, 'record lists: credential columns are not sort keys');
    $check(strpos($list, '(?:email|username|activation|registerDate|lastvisitDate)$/i\', $filter_order) && !in_array($filter_order, (array) $this->order_cols, true))') !== false, 'record lists: contact data columns are sort keys only of a list that names them');
    $users = source('admin/models/users.php');
    $check(strpos($users, "if (\$this->getState('filter_order') !== 'a.activation')") !== false && strpos($users, '$order = "CASE WHEN a.activation IN (\'\', \'0\') THEN 0 ELSE 1 END " . $dir . \', a.name ASC\';') !== false && strpos($users, "\$dir   = strtoupper((string) \$this->getState('filter_order_Dir')) === 'DESC' ? 'DESC' : 'ASC';") !== false, 'users list: the Activated column is ordered by the status it shows, not by the activation token');
    $check(substr_count($list, "\$this->_triggerFinderSaveEvent('onFinder") === 2 && strpos($list, "'flexicontent_types'      => 'com_flexicontent.type'") !== false, 'access toggle: Smart Search is told about items, categories and types');
    $modhelper = source('modules/mod_flexicontent/helper.php');
    $check(strpos($modhelper, "@unserialize(\$dynamic_cids, array('allowed_classes' => false))") !== false && strpos($modhelper, "' AND c.published = 1'") !== false, 'module category data: no objects, published categories only');
    $check(strpos(source('site/classes/flexicontent.categories.php'), "\$all_cats = array_values(array_unique(array_filter(array_map('intval', array_filter(\$all_cats, 'is_scalar')))));") !== false, 'category helper: ids are integers');
    $check(strpos(source('modules/mod_flexitagcloud/helper.php'), "array_values(array_filter(array_map('intval', array_filter(\$cids, 'is_scalar'))))") !== false, 'tag cloud: category ids are integers');

    eval('final class GroupValueFixture { public ' . methodSource(source('plugins/flexicontent_fields/fieldgroup/fieldgroup.php'), 'getGroupFieldsValues') . ' }');
    $group = new GroupValueFixture;
    $field = (object) [];
    $maxCount = 1;
    foreach (['image', 'file', 'mediafile'] as $name) {
        $groups = [7 => (object) ['name' => $name]];
        foreach ([true, false] as $restored) {
            $item = (object) ['fields' => [$name => (object) ['value' => ['example'], 'value_from_request' => $restored]]];
            $group->getGroupFieldsValues($field, $item, $groups, $maxCount);
            $check($groups[7]->value_from_request === $restored && $groups[7]->value === ['example'], 'grouped field preserves value provenance for ' . $name);
        }
    }

    $item = (object) ['fieldvalues' => [7 => ['original']], 'fields' => ['text' => (object) ['value_from_request' => true, 'value' => ['changed']]]];
    $groups = [7 => (object) ['name' => 'text']];
    $group->getGroupFieldsValues($field, $item, $groups, $maxCount);
    $check($groups[7]->value === ['changed'] && $item->fieldvalues[7] === ['original'], 'a cached image lookup cannot replace restored group edits');
    // Use a dispatcher double so a rejected task cannot perform a filesystem operation.
    class TemplateDispatchRecorder {
        public function execute($task) { return strtolower($task); }
    }
    eval('class TemplateRouteFixture extends TemplateDispatchRecorder { public '
        . methodSource(source('admin/controllers/templates.raw.php'), 'execute') . ' }');
    $controller = new TemplateRouteFixture();
    $app = \Joomla\CMS\Factory::$app = new class {
        public $client = 'site';
        public function isClient($client) { return $this->client === $client; }
    };
    $check($controller->execute('getLayoutParams') === 'getlayoutparams', 'site form can request layout parameters');
    foreach (['savelayoutfile', 'remove', 'duplicate', 'loadlayoutfile', 'publish', 'display', 'unregistered'] as $task) {
        try {
            $controller->execute($task);
            $check(false, 'site template dispatcher accepted ' . $task);
        } catch (\RuntimeException $e) {
            $check($e->getCode() === 403, 'site template dispatcher refuses ' . $task . ' with 403');
        }
    }
    $app->client = 'administrator';
    foreach (['getlayoutparams', 'savelayoutfile', 'loadlayoutfile', 'duplicate', 'remove'] as $task) {
        $check($controller->execute($task) === $task, 'administrator dispatches template task ' . $task);
    }

    foreach (['admin/views/template/view.html.php', 'admin/views/template/tmpl/default.php', 'admin/views/templates/tmpl/default.php', 'admin/views/templates/tmpl/duplicate.php'] as $view) {
        $check(strpos(source($view), 'FlexicontentHelperPerm::canWriteTemplates()') !== false, 'template editor controls use the write permission in ' . $view);
    }
    $permission = methodSource(source('site/helpers/permission.php'), 'canWriteTemplates');
    $app = \Joomla\CMS\Factory::$app = new class {
        public $client, $rootAdmin, $manageTemplates;
        public function isClient($name) { return $this->client === $name; }
        public function getIdentity() { return $this; }
        public function authorise($action, $asset = null) {
            if ($action === 'core.admin' && $asset === null) return $this->rootAdmin;
            return $this->manageTemplates && $action === 'core.manage' && $asset === 'com_templates';
        }
    };
    if (!class_exists('FlexicontentHelperPerm')) {
        eval('class FlexicontentHelperPerm {
            public static $templates;
            public static function getPerm() { return (object) ["CanTemplates" => self::$templates]; }
            public static ' . $permission . '
        }');
    }
    // Exercise the editor toolbar and the actions cell with each role's actual helper result.
    $toolbar = source('admin/views/template/view.html.php');
    $start = strpos($toolbar, 'if (!$ismodal) {', strpos($toolbar, "getToolbar('toolbar')"));
    $toolbar = substr($toolbar, $start, strpos($toolbar, '// Create / load layout parameters', $start) - $start);
    $list = source('admin/views/templates/tmpl/default.php');
    $start = strpos($list, '<?php if ($canWriteTemplates) : ?>');
    $cell = substr($list, $start, strpos($list, '</td>', $start) - $start);
    $renderActions = (function ($cell, $canWriteTemplates) {
        $row = (object) ['name' => 'custom'];
        $basetemplates = [];
        $copylink = $delTmpl_icon = $copyTmpl_icon = '';
        ob_start();
        eval('?>' . $cell);
        return ob_get_clean();
    })->bindTo((object) ['btn_sm_class' => 'btn']);
    $ismodal = false;
    foreach ([
        ['Super User', 'administrator', true, true, true, true],
        ['Administrator', 'administrator', true, true, false, false],
        ['Manager', 'administrator', true, false, false, false],
        ['missing Templates right', 'administrator', false, true, true, false],
        ['front-end Super User', 'site', true, true, true, false],
    ] as [$label, $app->client, $templates, $app->manageTemplates, $app->rootAdmin, $expected]) {
        FlexicontentHelperPerm::$templates = $templates;
        $canWrite = FlexicontentHelperPerm::canWriteTemplates();
        $check($canWrite === $expected, $label . ': template write permission');
        \Joomla\CMS\Toolbar\ToolbarHelper::$tasks = [];
        eval($toolbar);
        $expectedTasks = $expected ? ['templates.apply', 'templates.save', 'templates.cancel'] : ['templates.cancel'];
        $check(\Joomla\CMS\Toolbar\ToolbarHelper::$tasks === $expectedTasks, $label . ': editor toolbar');
        $actions = $renderActions($cell, $canWrite);
        $check((strpos($actions, 'deletable-template') !== false) === $expected, $label . ': delete action');
        $check((strpos($actions, 'FLEXI_DUPLICATE_TEMPLATE') !== false) === $expected, $label . ': duplicate action');
    }
    $editor = source('admin/views/template/tmpl/default.php');
    $check(strpos($editor, "\$use_editor = \$canWriteSource &&") !== false
        && strpos($editor, "\$canWriteSource ? '' : 'readonly'") !== false, 'non-writers see the read-only source editor');
    foreach (['duplicate', 'remove', 'savelayoutfile'] as $writeTask) {
        $check(strpos(methodSource(source('admin/controllers/templates.raw.php'), $writeTask), '!FlexicontentHelperPerm::canWriteTemplates()') !== false, $writeTask . ': server checks write permission');
    }
    $check(strpos(methodSource(source('admin/controllers/templates.php'), 'save'), 'FlexicontentHelperPerm::canWriteTemplates()') !== false, 'positions and parameters require write permission');

    if ($failures) { fwrite(STDERR, implode("\n", $failures) . "\n" . count($failures) . ' of ' . $checks . " checks failed\n"); exit(1); }
    echo $checks . " checks passed\n";
}
