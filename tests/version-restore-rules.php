<?php
/**
 * Version restore. Fields that the back-end item form hides (form hidden 2 or 3, or the backend_hidden option) keep
 * their stored values, as a save of that form keeps them: they are neither deleted nor reinserted. The edit, approval
 * and field value permissions still refuse before any write, a missing version changes nothing, a failed write is
 * undone (InnoDB rollback, MyISAM copy of the old rows), and the restore task turns a refusal or a database error into
 * the normal message on the edit form, checking the item in only after a restore.
 * Runs the real model and controller methods against doubles; no Joomla bootstrap, no database.
 */
namespace Joomla\CMS {
    final class Factory {
        public static $app, $db;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($service) { return Factory::$db; } }; }
    }
}
namespace Joomla\CMS\Language {
    final class Text {
        public static function _($key) { return $key; }
        public static function sprintf($key, ...$args) { return $key . ' ' . implode(' ', $args); }
    }
}
namespace Joomla\CMS\Session {
    final class Session { public static function checkToken($method = 'post') { return true; } }
}
namespace Joomla\CMS\Access\Exception {
    class NotAllowed extends \RuntimeException {}
}
namespace Joomla\CMS\Log {
    final class Log {
        const EMERGENCY = 1, ALERT = 2, CRITICAL = 4, ERROR = 8, WARNING = 16, NOTICE = 32, INFO = 64, DEBUG = 128, ALL = 30719;
        public static $loggers = array(), $entries = array();
        public static function addLogger(array $options, $priorities = self::ALL, $categories = array(), $exclude = false) { self::$loggers[] = array($options, $priorities, $categories); }
        public static function add($entry, $priority = self::INFO, $category = '') { self::$entries[] = array($entry, $priority, $category); }
    }
}
namespace Joomla\Database {
    interface DatabaseInterface {}
}
namespace Joomla\Database\Exception {
    class ExecutionFailureException extends \RuntimeException {}
    class PrepareStatementFailureException extends \RuntimeException {}
    class ConnectionFailureException extends \RuntimeException {}
}
namespace Joomla\Registry {
    final class Registry {
        private $data;
        public function __construct($data = null) { $this->data = is_string($data) ? (array) json_decode($data, true) : (array) $data; }
        public function get($name, $default = null) { return isset($this->data[$name]) && $this->data[$name] !== '' ? $this->data[$name] : $default; }
    }
}
namespace {
    define('_JEXEC', 1);
    define('JPATH_SITE', dirname(__DIR__));
    define('JPATH_ADMINISTRATOR', sys_get_temp_dir() . '/fc-version-restore-' . bin2hex(random_bytes(6)));

    // A notice or warning of the checked code fails the run; a deprecation notice of a newer PHP version is only shown
    set_error_handler(static function ($severity, $message, $file, $line) {
        if ($severity & (E_DEPRECATED | E_USER_DEPRECATED)) return false;
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });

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

    // The article, field, version and field value tables. The article table is transactional; the field value table is
    // transactional only when its engine is InnoDB, so a rollback leaves a MyISAM table as the failed write left it.
    final class RestoreDb implements \Joomla\Database\DatabaseInterface {
        public $content = array(), $fields = array(), $versions = array(), $relations = array(), $engine = 'InnoDB';
        public $log = array(), $writes = 0, $inserted = array(), $insertColumns = array(), $failInsertField = null, $commits = 0, $rollbacks = 0;
        private $sql = '', $saved = null;
        public function quote($value) { return "'" . str_replace("'", "''", (string) $value) . "'"; }
        public function replacePrefix($sql) { return str_replace('#__', 'jos_', $sql); }
        public function setQuery($sql) { $this->sql = (string) $sql; $this->log[] = $this->sql; return $this; }
        public function transactionStart() { $this->saved = array($this->relations, $this->content); }
        public function transactionCommit() { ++$this->commits; $this->saved = null; }
        public function transactionRollback() {
            ++$this->rollbacks;
            if ($this->saved) {
                if (strcasecmp($this->engine, 'InnoDB') === 0) $this->relations = $this->saved[0];
                $this->content = $this->saved[1];
            }
            $this->saved = null;
        }
        public function loadObject() {
            if (preg_match('/^SELECT a\.id, a\.created_by, a\.state, a\.catid, e\.type_id FROM #__content AS a LEFT JOIN #__flexicontent_items_ext AS e ON e\.item_id = a\.id WHERE a\.id = (\d+) FOR UPDATE$/', $this->sql, $m)) {
                return isset($this->content[$m[1]]) ? (object) array_diff_key($this->content[$m[1]], array('version' => 0)) : null;
            }
            throw new \RuntimeException('Unexpected query: ' . $this->sql);
        }
        public function loadResult() {
            if ($this->sql === "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'jos_flexicontent_fields_item_relations'") return $this->engine;
            throw new \RuntimeException('Unexpected query: ' . $this->sql);
        }
        public function loadObjectList() {
            $rows = array();
            if (preg_match('/^SELECT iv\.field_id, iv\.item_id, iv\.value, iv\.valueorder, iv\.suborder, f\.iscore, f\.valueseditable FROM #__flexicontent_items_versions AS iv JOIN #__flexicontent_fields AS f ON f\.id = iv\.field_id WHERE iv\.item_id = (\d+) AND iv\.version = (\d+)$/', $this->sql, $m)) {
                foreach ($this->versions as $v) {
                    if ($v[1] != $m[1] || $v[5] != $m[2] || !isset($this->fields[$v[0]])) continue;
                    $f = $this->fields[$v[0]];
                    $rows[] = (object) array('field_id' => (string) $v[0], 'item_id' => (string) $v[1], 'value' => $v[4], 'valueorder' => (string) $v[2], 'suborder' => (string) $v[3],
                        'iscore' => (string) $f['iscore'], 'valueseditable' => (string) $f['valueseditable']);
                }
                return $rows;
            }
            if (preg_match('/^SELECT f\.id, f\.formhidden, f\.attribs FROM #__flexicontent_fields AS f WHERE f\.iscore = 0 AND \(f\.id IN \(([\d,]+)\) OR f\.id IN \(SELECT r\.field_id FROM #__flexicontent_fields_item_relations AS r WHERE r\.item_id = (\d+)\)\)$/', $this->sql, $m)) {
                $ids = explode(',', $m[1]);
                foreach ($this->relations as $r) if ($r[1] == $m[2]) $ids[] = (string) $r[0];
                foreach ($this->fields as $id => $f) {
                    if (!$f['iscore'] && in_array((string) $id, $ids, true)) $rows[] = (object) array('id' => (string) $id, 'formhidden' => (string) $f['formhidden'], 'attribs' => $f['attribs']);
                }
                return $rows;
            }
            if (preg_match('/^SELECT r\.field_id, r\.valueorder, r\.suborder, r\.value FROM #__flexicontent_fields_item_relations AS r JOIN #__flexicontent_fields AS f ON f\.id = r\.field_id WHERE f\.iscore = 0 AND f\.valueseditable <> 0 AND r\.item_id = (\d+)$/', $this->sql, $m)) {
                foreach ($this->relations as $r) {
                    $f = isset($this->fields[$r[0]]) ? $this->fields[$r[0]] : null;
                    if ($r[1] == $m[1] && $f && !$f['iscore'] && $f['valueseditable']) $rows[] = (object) array('field_id' => (string) $r[0], 'valueorder' => (string) $r[2], 'suborder' => (string) $r[3], 'value' => $r[4]);
                }
                return $rows;
            }
            if (preg_match('/^SELECT \* FROM #__flexicontent_fields_item_relations WHERE item_id = (\d+)$/', $this->sql, $m)) {
                foreach ($this->relations as $r) {
                    if ($r[1] == $m[1]) $rows[] = (object) array('field_id' => (string) $r[0], 'item_id' => (string) $r[1], 'valueorder' => (string) $r[2], 'suborder' => (string) $r[3], 'value' => $r[4]);
                }
                return $rows;
            }
            throw new \RuntimeException('Unexpected query: ' . $this->sql);
        }
        public function execute() {
            if (preg_match('/^DELETE FROM #__flexicontent_fields_item_relations WHERE item_id = (\d+)(?: AND field_id NOT IN \(([\d,]+)\))?$/', $this->sql, $m)) {
                ++$this->writes;
                $keep = isset($m[2]) ? explode(',', $m[2]) : array();
                $this->relations = array_values(array_filter($this->relations, function ($r) use ($m, $keep) { return $r[1] != $m[1] || in_array((string) $r[0], $keep, true); }));
                return true;
            }
            if (preg_match('/^UPDATE #__content SET version = (\d+) WHERE id = (\d+)$/', $this->sql, $m)) {
                ++$this->writes;
                $this->content[$m[2]]['version'] = (int) $m[1];
                return true;
            }
            throw new \RuntimeException('Unexpected statement: ' . $this->sql);
        }
        public function insertObject($table, $object) {
            if ($table !== '#__flexicontent_fields_item_relations') throw new \RuntimeException('Unexpected insert into ' . $table);
            ++$this->writes;
            if ($this->failInsertField !== null && (int) $object->field_id === $this->failInsertField) {
                $this->failInsertField = null;
                throw new \Joomla\Database\Exception\ExecutionFailureException("Deadlock found when trying to get lock on 'jos_flexicontent_fields_item_relations'", 1213);
            }
            $columns = array_keys(get_object_vars($object));
            sort($columns);
            $this->insertColumns[] = implode(',', $columns);
            $this->inserted[] = (int) $object->field_id;
            $this->relations[] = array((int) $object->field_id, (int) $object->item_id, (int) $object->valueorder, (int) $object->suborder, $object->value);
            return true;
        }
    }

    final class RestoreUser {
        public $id, $rights;
        public function __construct($id, array $rights = array()) { $this->id = $id; $this->rights = $rights; }
        public function authorise($action, $asset = null) { return in_array($action . '@' . $asset, $this->rights, true); }
        public function get($name, $default = null) { return isset($this->$name) ? $this->$name : $default; }
    }
    final class RestoreSession {
        public function has($name, $group = null) { return false; }
        public function get($name, $default = null, $group = null) { return $default; }
    }
    final class RestoreApp {
        public $identity, $headers = array();
        public function getIdentity() { return $this->identity; }
        public function getSession() { return new RestoreSession; }
        public function setHeader($name, $value, $replace = false) { $this->headers[] = array($name, $value); }
    }
    final class RestoreInput {
        private $data;
        public function __construct(array $data) { $this->data = $data; }
        public function getInt($name, $default = 0) { return isset($this->data[$name]) ? (int) $this->data[$name] : $default; }
    }
    final class FlexicontentHelperPerm {
        public static function checkTypeAccess($type_id, $rule) { return true; }
    }
    final class flexicontent_db {
        public static $typed = 0;
        public static function setValues_commonDataTypes($obj) { ++self::$typed; }
    }

    // The record table of the restore task (its file is loaded with require_once from the administrator folder)
    final class Restoretablefixture {
        public static $checkedOutBy = 0, $checkins = 0;
        public $checked_out = 0;
        public function __construct($db) {}
        public function load($id) { $this->checked_out = self::$checkedOutBy; return true; }
        public function checkin() { ++self::$checkins; self::$checkedOutBy = 0; return true; }
    }
    mkdir(JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables', 0777, true);
    file_put_contents(JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/restoretablefixture.php', '<?php ');
    register_shutdown_function(static function () {
        @unlink(JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/restoretablefixture.php');
        foreach (array('/components/com_flexicontent/tables', '/components/com_flexicontent', '/components', '') as $dir) @rmdir(JPATH_ADMINISTRATOR . $dir);
    });

    // The real restore of the item model, with its helpers and its edit and edit state checks
    $model = source('admin/models/parentclassitem.php');
    eval('final class RestoreModelFixture {
        public $_db, $type_alias = "com_content.article";
        public function __construct($db) { $this->_db = $db; }
        public function getRecord($id) { return isset($this->_db->content[$id]) ? (object) $this->_db->content[$id] : null; }
        public ' . methodSource($model, 'restore') . '
        private ' . methodSource($model, 'getBackendHiddenRestoreFields') . '
        private ' . methodSource($model, 'getProtectedRestoreFields') . '
        public ' . methodSource($model, 'canEdit') . '
        public ' . methodSource($model, 'canEditState') . '
    }');

    // The real restore task of the items controller
    eval('final class RestoreControllerFixture {
        public $input, $record_name = "item", $records_jtable = "restoretablefixture", $returnURL = "index.php?option=com_flexicontent&view=items", $redirect;
        private $model;
        public function __construct($model, array $request) { $this->model = $model; $this->input = new RestoreInput($request); }
        public function getModel($name) { return $this->model; }
        public function setRedirect($url, $msg = null, $type = null) { $this->redirect = array($url, $msg, $type); }
        public ' . methodSource(source('admin/controllers/items.php'), 'restore') . '
    }');

    // Item 10 is at version 5; version 3 is restored. Item 20 shares the table and must never change.
    //   1 plain field (two values)     2 form hidden in the back-end   3 form hidden everywhere   4 backend_hidden option
    //   5 form hidden on the site only 6 values editable by right only 7 by right only and hidden in the back-end
    //   8 core field                   9 backend_hidden option off     11 hidden, value in the live item only
    //   12 hidden, value in the version only
    $fixture = function (array $changes = array()) {
        $db = new RestoreDb;
        $field = function ($formhidden = 0, $attribs = '', $valueseditable = 0, $iscore = 0) { return compact('formhidden', 'attribs', 'valueseditable', 'iscore'); };
        $db->fields = array(1 => $field(), 2 => $field(2), 3 => $field(3), 4 => $field(0, '{"backend_hidden":"1"}'), 5 => $field(1), 6 => $field(0, '', 1),
            7 => $field(2, '', 1), 8 => $field(0, '', 0, 1), 9 => $field(0, '{"backend_hidden":"0","frontend_hidden":"1"}'), 11 => $field(0, '{"backend_hidden":1}'), 12 => $field(3));
        $db->content = array(10 => array('id' => 10, 'created_by' => 31, 'state' => 1, 'catid' => 2, 'type_id' => 1, 'version' => 5),
            20 => array('id' => 20, 'created_by' => 31, 'state' => 1, 'catid' => 2, 'type_id' => 1, 'version' => 2));
        // relations: field, item, valueorder, suborder, value
        $db->relations = array(array(1, 10, 1, 1, 'current text'), array(2, 10, 1, 1, 'current 2'), array(3, 10, 1, 1, 'current 3'), array(4, 10, 1, 1, 'current 4'),
            array(5, 10, 1, 1, 'current 5'), array(6, 10, 1, 1, 'same restricted'), array(7, 10, 1, 1, 'current 7'), array(9, 10, 1, 1, 'current 9'),
            array(11, 10, 1, 1, 'live only hidden'), array(1, 20, 1, 1, 'other item'), array(2, 20, 1, 1, 'other item hidden'));
        // versions: field, item, valueorder, suborder, value, version
        $db->versions = array(array(1, 10, 1, 1, 'old text', 3), array(1, 10, 2, 1, 'old text 2', 3), array(2, 10, 1, 1, 'old 2', 3), array(3, 10, 1, 1, 'old 3', 3),
            array(4, 10, 1, 1, 'old 4', 3), array(5, 10, 1, 1, 'old 5', 3), array(6, 10, 1, 1, 'same restricted', 3), array(7, 10, 1, 1, 'old 7', 3),
            array(8, 10, 1, 1, 'core value', 3), array(9, 10, 1, 1, 'old 9', 3), array(12, 10, 1, 1, 'version only hidden', 3), array(1, 10, 1, 1, 'newest', 5));
        foreach ($changes as $change) $change($db);
        \Joomla\CMS\Factory::$db = $db;
        return $db;
    };
    $values = function (RestoreDb $db, $itemId) {
        $rows = array_filter($db->relations, function ($r) use ($itemId) { return $r[1] == $itemId; });
        usort($rows, function ($a, $b) { return array($a[0], $a[2], $a[3]) <=> array($b[0], $b[2], $b[3]); });
        $out = array();
        foreach ($rows as $r) $out[$r[0]][] = $r[4];
        return $out;
    };
    $setVersionValue = function ($fieldId, $value) { return function ($db) use ($fieldId, $value) {
        foreach ($db->versions as $i => $v) if ($v[0] === $fieldId && $v[5] === 3) $db->versions[$i][4] = $value;
    }; };
    $dropVersionValue = function ($fieldId) { return function ($db) use ($fieldId) {
        $db->versions = array_values(array_filter($db->versions, function ($v) use ($fieldId) { return !($v[0] === $fieldId && $v[5] === 3); }));
    }; };
    $setState = function ($state) { return function ($db) use ($state) { $db->content[10]['state'] = $state; }; };

    $app = \Joomla\CMS\Factory::$app = new RestoreApp;
    $approver   = new RestoreUser(31, array('core.edit@com_content.article.10', 'core.edit.state@com_content.article.10'));
    $editorOnly = new RestoreUser(31, array('core.edit@com_content.article.10'));
    $autoApprover = new RestoreUser(31, array('core.edit@com_content.article.10', 'flexicontent.autoapprovechanges@com_flexicontent'));
    $stranger   = new RestoreUser(40, array('core.edit.state@com_content.article.10'));
    $fieldEditor = new RestoreUser(31, array_merge($approver->rights, array('flexicontent.editfieldvalues@com_flexicontent.field.6', 'flexicontent.editfieldvalues@com_flexicontent.field.7')));
    $restore = function (RestoreDb $db, $user, $version = 3, $id = 10) use ($app) {
        $app->identity = $user;
        try { return (new RestoreModelFixture($db))->restore($version, $id); }
        catch (\Throwable $e) { return $e; }
    };

    $keptByDelete = function (RestoreDb $db) {
        $delete = array_values(preg_grep('/^DELETE /', $db->log));
        if (count($delete) !== 1 || !preg_match('/ AND field_id NOT IN \(([\d,]+)\)$/', $delete[0], $m)) return $delete;
        $kept = array_map('intval', explode(',', $m[1]));
        sort($kept);
        return $kept;
    };

    // 1. Back-end hidden fields keep their stored values, other fields are restored. The user may edit every field
    //    value, so only the item form decides what is kept.
    $db = $fixture();
    $before = $values($db, 10);
    $other = $values($db, 20);
    $result = $restore($db, $fieldEditor);
    $after = $values($db, 10);
    $check($result === true && $db->commits === 1 && $db->rollbacks === 0, 'restore: the version is restored: ' . (is_object($result) ? get_class($result) . ' ' . $result->getMessage() : var_export($result, true)));
    $check(($after[1] ?? null) === array('old text', 'old text 2'), 'restore: an editable field gets the values of the version');
    foreach (array(2 => 'form hidden in the back-end', 3 => 'form hidden everywhere', 4 => 'with the backend_hidden option', 7 => 'form hidden in the back-end whose values need a right') as $fieldId => $label) {
        $check(($after[$fieldId] ?? null) === $before[$fieldId], 'restore: a field ' . $label . ' keeps its current value');
    }
    $check(($after[5] ?? null) === array('old 5'), 'restore: a field hidden on the site only is shown in the back-end form, so it is restored');
    $check(($after[9] ?? null) === array('old 9'), 'restore: a backend_hidden option that is off does not keep the value');
    $check(($after[11] ?? null) === array('live only hidden'), 'restore: a hidden value the version lacks is not deleted');
    $check(!isset($after[12]), 'restore: a hidden value only the version has is not inserted');
    $check(!isset($after[8]), 'restore: a core field is not written to the field values');
    $check($db->inserted === array(1, 1, 5, 6, 9), 'restore: only the restored fields are reinserted: ' . json_encode($db->inserted));
    $check($keptByDelete($db) === array(2, 3, 4, 7, 11, 12), 'restore: the delete keeps the hidden fields: ' . json_encode($keptByDelete($db)));
    $check(array_unique($db->insertColumns) === array('field_id,item_id,suborder,value,valueorder'), 'restore: the field value rows are inserted without the field properties');
    $check($db->content[10]['version'] === 3, 'restore: the article records the restored version');
    $check($values($db, 20) === $other && $db->content[20]['version'] === 2, 'restore: another item is not touched');
    $check(flexicontent_db::$typed === 5, 'restore: every reinserted value gets its typed columns');
    $check(strpos(methodSource($model, 'saveFields'), "\$is_hidden_be  = \$checkACL && \$isAdmin && (\$field->formhidden==2 || \$field->formhidden==3 || \$field->parameters->get('backend_hidden'));") !== false,
        'restore: a back-end save keeps the same fields (form hidden 2 or 3, or backend_hidden)');

    // Without the field value rights: the hidden field does not refuse the restore, the unchanged protected field is kept too
    $db = $fixture();
    $result = $restore($db, $approver);
    $after = $values($db, 10);
    $check($result === true && $db->commits === 1, 'restore: a changed hidden field whose values need a right does not refuse the restore');
    $check(($after[7] ?? null) === array('current 7') && ($after[6] ?? null) === array('same restricted') && ($after[1] ?? null) === array('old text', 'old text 2'),
        'restore: hidden and protected fields keep their values while the others are restored');
    $check($db->inserted === array(1, 1, 5, 9) && $keptByDelete($db) === array(2, 3, 4, 6, 7, 11, 12), 'restore: protected fields are neither deleted nor reinserted: ' . json_encode(array($db->inserted, $keptByDelete($db))));

    // 2. A missing version or article changes nothing
    foreach (array(array(99, 10, 'a version that does not exist'), array(3, 999, 'an article that does not exist'), array(5, 20, 'a version of another item')) as list($version, $id, $label)) {
        $db = $fixture();
        $before = $db->relations;
        $result = $restore($db, $approver, $version, $id);
        $check($result === false && $db->writes === 0 && $db->relations === $before && $db->rollbacks === 1 && $db->commits === 0, 'restore: nothing is written for ' . $label);
    }

    // 3. Edit right and approval, checked before any write
    $refused = function ($label, RestoreDb $db, $user) use ($restore) {
        $before = $db->relations;
        $content = $db->content;
        $result = $restore($db, $user);
        return array($result instanceof \Joomla\CMS\Access\Exception\NotAllowed && $result->getCode() === 403 && $result->getMessage() === 'FLEXI_ALERTNOTAUTH_TASK'
            && $db->writes === 0 && $db->relations === $before && $db->content === $content && $db->rollbacks === 1 && $db->commits === 0, 'restore is refused before any write: ' . $label);
    };
    $check(...$refused('no edit right', $fixture(), $stranger));
    $check(...$refused('a published article and no right to approve', $fixture(), $editorOnly));
    foreach (array(-3, -4) as $state) {
        $db = $fixture(array($setState($state)));
        $check($restore($db, $editorOnly) === true && $values($db, 10)[1] === array('old text', 'old text 2'), 'restore: an editor restores an article in state ' . $state . ' without the right to approve');
    }
    $db = $fixture();
    $check($restore($db, $autoApprover) === true && $db->commits === 1, 'restore: the right to approve own changes is enough');

    // 4. Fields whose values need a right
    $check(...$refused('a changed value that needs a right', $fixture(array($setVersionValue(6, 'other restricted'))), $approver));
    $check(...$refused('the removal of a value that needs a right', $fixture(array($dropVersionValue(6))), $approver));
    $db = $fixture(array($setVersionValue(6, 'other restricted')));
    $check($restore($db, $fieldEditor) === true && $values($db, 10)[6] === array('other restricted'), 'restore: a user with the right restores that value');
    $db = $fixture(array($dropVersionValue(7)));
    $check($restore($db, $approver) === true && $values($db, 10)[7] === array('current 7'), 'restore: a hidden field that needs a right is kept when the version lacks it');

    // 5. A failed write is undone
    $db = $fixture();
    $before = $values($db, 10);
    $db->failInsertField = 5;
    $result = $restore($db, $approver);
    $check($result instanceof \Joomla\Database\Exception\ExecutionFailureException && $values($db, 10) === $before && $db->content[10]['version'] === 5
        && $db->rollbacks === 1 && $db->commits === 0, 'restore: InnoDB rolls a failed write back');
    $check(!preg_grep('/^SELECT \* FROM #__flexicontent_fields_item_relations/', $db->log), 'restore: InnoDB needs no copy of the old rows');
    $db = $fixture(array(function ($db) { $db->engine = 'MyISAM'; }));
    $before = $values($db, 10);
    $other = $values($db, 20);
    $db->failInsertField = 5;
    $result = $restore($db, $approver);
    $check($result instanceof \Joomla\Database\Exception\ExecutionFailureException && $values($db, 10) === $before && $values($db, 20) === $other
        && $db->content[10]['version'] === 5 && $db->rollbacks === 1 && $db->commits === 0, 'restore: MyISAM gets the old rows back after a failed write, hidden fields included');

    // 6. The restore task
    $task = function (RestoreDb $db, $user, $version = 3) use ($app) {
        $app->identity = $user;
        Restoretablefixture::$checkins = 0;
        Restoretablefixture::$checkedOutBy = 31;
        \Joomla\CMS\Log\Log::$entries = \Joomla\CMS\Log\Log::$loggers = array();
        $controller = new RestoreControllerFixture(new RestoreModelFixture($db), array('id' => 10, 'version' => $version));
        try { $controller->restore(); }
        catch (\Throwable $e) { return array(null, $e); }
        return array($controller->redirect, null);
    };
    $editURL = 'index.php?option=com_flexicontent&task=items.edit&cid[]=10';

    $db = $fixture();
    list($redirect, $error) = $task($db, $approver);
    $check($error === null && $redirect === array($editURL, 'FLEXI_VERSION_RESTORED 3', null) && Restoretablefixture::$checkins === 1, 'task: a restore checks the item in and says so: ' . json_encode($redirect));

    foreach (array(
        array('no right to approve', $fixture(), $editorOnly),
        array('a changed value that needs a right', $fixture(array($setVersionValue(6, 'other restricted'))), $approver),
    ) as list($label, $db, $user)) {
        $before = $db->relations;
        list($redirect, $error) = $task($db, $user);
        $check($error === null && $redirect === array($editURL, 'FLEXI_ALERTNOTAUTH_TASK', 'error'), 'task: a refusal (' . $label . ') returns to the form with its message: ' . json_encode(array($redirect, $error ? $error->getMessage() : null)));
        $check(Restoretablefixture::$checkins === 0 && Restoretablefixture::$checkedOutBy === 31 && $db->relations === $before, 'task: a refusal (' . $label . ') leaves the item checked out and unchanged');
    }

    $db = $fixture();
    $before = $db->relations;
    $db->failInsertField = 1;
    list($redirect, $error) = $task($db, $approver);
    $check($error === null && $redirect === array($editURL, 'FLEXI_VERSION_RESTORE_FAILED 3', 'error'), 'task: a database error returns to the form with the restore failed message: ' . json_encode($redirect));
    $check($redirect && strpos($redirect[1], 'Deadlock') === false, 'task: the database error is not shown to the user');
    $entries = \Joomla\CMS\Log\Log::$entries;
    $check(count($entries) === 1 && $entries[0][1] === \Joomla\CMS\Log\Log::ERROR && strpos($entries[0][0], 'Deadlock') !== false && strpos($entries[0][0], 'item 10') !== false,
        'task: the database error is logged as an error: ' . json_encode($entries));
    $loggers = \Joomla\CMS\Log\Log::$loggers;
    $check(count($loggers) === 1 && $entries && in_array($entries[0][2], $loggers[0][2], true) && ($loggers[0][1] & \Joomla\CMS\Log\Log::ERROR), 'task: the log category of the error is written to a log file');
    $check(Restoretablefixture::$checkins === 0 && Restoretablefixture::$checkedOutBy === 31 && $db->relations === $before, 'task: a database error leaves the item checked out and unchanged');

    $db = $fixture();
    list($redirect, $error) = $task($db, $approver, 99);
    $check($error === null && $redirect === array($editURL, 'FLEXI_NOTHING_TO_RESTORE', null) && Restoretablefixture::$checkins === 0, 'task: a missing version says there is nothing to restore');
    $db = $fixture();
    list($redirect, $error) = $task($db, $approver, 0);
    $check($error === null && $redirect === array($editURL, 'FLEXI_NOTHING_TO_RESTORE', null) && $db->log === array(), 'task: no version, no query');

    restore_error_handler();
    if ($failures) { fwrite(STDERR, implode("\n", $failures) . "\n" . count($failures) . ' of ' . $checks . " checks failed\n"); exit(1); }
    echo $checks . " checks passed\n";
}
