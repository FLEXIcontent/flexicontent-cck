<?php
/**
 * The low records of the review re-check of 30 November 2026:
 *
 *  1. Thumbnail filters: every served filter has a rule for its numbers, a name without a rule is refused; the density
 *  2. Item form: the states that need an extra right (archived, pending approval, to write), and values that are no state
 *  3. Categories: the tasks of the category manager act on the categories of Articles only
 *  4. CSV import: a new item counts against the item limit of its author
 *
 * The other records have their checks next to the code they belong to: the language and category rules of an article
 * save in article-save-rules.php, the layout parameter names in followup-review-fixes.php, the overlapping review
 * deletion in review-vote-accounting.php, the text filter of the lists in third-review-leads.php.
 *
 * Runs the real methods with stand-ins for Joomla and the database.
 */
namespace Joomla\CMS {
    class Factory
    {
        public static $app;
        public static $db;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($name) { return Factory::$db; } }; }
    }
}

namespace {
    define('_JEXEC', 1);
    define('FLEXI_CAT_EXTENSION', 'com_content');

    use Joomla\CMS\Factory;

    $root = dirname(__DIR__);
    require $root . '/site/librairies/phpthumb/phpThumb.flexi_guard.php';

    $checks = 0;
    $failures = array();
    $check = function ($condition, $message) use (&$checks, &$failures) {
        $checks++;
        if (!$condition) $failures[] = $message;
    };
    function methodSource($source, $name) {
        $start = strpos($source, 'function ' . $name . '(');
        if ($start === false) throw new RuntimeException('method not found: ' . $name);
        $method = ''; $depth = 0; $opened = false;
        foreach (token_get_all('<?php ' . substr($source, $start)) as $token) {
            if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
            $method .= is_array($token) ? $token[1] : $token;
            if ($token === '{') { ++$depth; $opened = true; }
            if ($token === '}' && --$depth === 0 && $opened) break;
        }
        return $method . "\n";
    }
    $source = function ($path) use ($root) { return str_replace("\r\n", "\n", file_get_contents($root . '/' . $path)); };


    // 1. Thumbnail filters
    $filter = static function ($f) { return flexicontent_phpthumb_filter_refusal((array) $f); };
    foreach (array(
        'gray', 'blur|2', 'usm|80|0.5|3', 'bord|2|0|0|000000', 'rot|90|ffffff',
        'size|600|400|1', 'size|0.5|0.5', 'size|800', 'size||400',
        'wmi|/images/watermark.png|BR|50|5', 'wmi|images/logo.png|BR|50|5|5|0', 'wmi|images/logo.png|100x50|75', 'wmi|images/logo.png',
        'wmt|Copyright 2026|3|BR|ffffff', 'wmt|Hello|12|C|ff0000|fonts/arial.ttf|100|5',
        'over|images/frame.png|0|10|50', 'over|images/frame.png', 'mask|images/mask.png|1', 'mask|images/mask.png',
        'hist|*|ff0000;00ff00|ffffff|100|50|BR|50', 'hist|RGB',
    ) as $f) {
        $check($filter($f) === null, 'filter is refused: ' . $f . ' (' . $filter($f) . ')');
    }
    foreach (array(
        'xyz|1' => 'unsupported filter', 'resize|9000|9000' => 'unsupported filter', 'SIZE|100|100' => 'unsupported filter', '' => 'unsupported filter',
        'size|6001|100' => 'invalid filter argument', 'size|100|99999' => 'invalid filter argument', 'size|100|100|2' => 'invalid filter argument', 'size|abc|100' => 'invalid filter argument',
        'size|100|100|1|5' => 'invalid filter arguments',
        'wmi|images/logo.png|BR|500' => 'invalid filter argument', 'wmi|images/logo.png|BR|50|99999' => 'invalid filter argument', 'wmi|images/logo.png|XX9|50' => 'invalid filter argument',
        'wmi|images/logo.png|BR|50|5|5|9999' => 'invalid filter argument',
        'wmt|Hello|500' => 'invalid filter argument', 'wmt|Hello|12|BR|zzzzzz' => 'invalid filter argument', 'wmt|Hello|12|BR|ffffff|a.ttf|100|99999' => 'invalid filter argument',
        'over|images/frame.png|2' => 'invalid filter argument', 'over|images/frame.png|0|99999' => 'invalid filter argument', 'over|images/frame.png|0|10|500' => 'invalid filter argument',
        'mask|images/mask.png|5' => 'invalid filter argument',
        'hist|*|ff0000|ffffff|99999' => 'invalid filter argument', 'hist|XYZ' => 'invalid filter argument',
    ) as $f => $reason) {
        $check($filter((string) $f) === $reason, 'filter ' . json_encode($f) . ': expected "' . $reason . '", got ' . json_encode($filter((string) $f)));
    }
    $check($filter('wmi|' . str_repeat('a', 200) . '.png|BR|50') === null && $filter('wmi|' . str_repeat('a', 500) . '.png') === 'filter is too long'
        && $filter('wmi|' . str_repeat('a', 300) . '.png') === 'invalid filter argument', 'filter with a file: a path of 200 characters is served, longer than 255 is not');
    $check($filter('gray|' . str_repeat('1', 100)) === 'filter is too long', 'filter without a file keeps its short limit');
    $check($filter(array('size|10|10', 'size|10|10', 'size|10|10', 'size|10|10', 'size|10|10', 'size|10|10', 'size|10|10')) === 'too many legacy filters', 'the new filters count in the limit of filters per request');
    // The density
    $get = array('src' => '/images/a.jpg', 'w' => '100');
    $check(flexicontent_phpthumb_refusal($get + array('dpi' => '300')) === null && flexicontent_phpthumb_refusal($get + array('dpi' => 72)) === null, 'density: a usual value is refused');
    foreach (array('5000', '0', '-1', 'abc', '1e3', '300.5', array('300')) as $dpi) {
        $check(flexicontent_phpthumb_refusal($get + array('dpi' => $dpi)) === 'parameter "dpi" is out of range', 'density ' . json_encode($dpi) . ' is accepted');
    }


    // 2. Item form: the state that is posted
    final class FlexicontentHelperPerm
    {
        public static $perm = array();
        public static function getPerm() { return (object) (self::$perm + array('CanConfig' => false, 'SuperAdmin' => false, 'CanArchives' => false, 'CanRights' => false)); }
    }
    $item_model = $source('admin/models/parentclassitem.php');
    eval('final class StateFixture { public ' . methodSource($item_model, 'canSetFormState') . ' }');
    $state = static function (array $perm, $value) { FlexicontentHelperPerm::$perm = $perm; return (new StateFixture)->canSetFormState($value); };
    foreach (array(1, 0, -5, -2) as $s) {
        $check($state(array(), $s), 'state ' . $s . ' is refused for a user who may change the state');
    }
    $check(!$state(array(), 2) && $state(array('CanArchives' => true), 2), 'archived: needs the right to archive items');
    foreach (array(-3, -4) as $s) {
        $check(!$state(array(), $s) && !$state(array('CanArchives' => true), $s), 'state ' . $s . ' is accepted without the right that the form asks for');
        $check($state(array('CanConfig' => true), $s) && $state(array('SuperAdmin' => true), $s), 'state ' . $s . ' is refused with that right');
    }
    foreach (array(3, -1, 99, -6, 7) as $s) {
        $check(!$state(array('CanConfig' => true, 'SuperAdmin' => true, 'CanArchives' => true), $s), 'value ' . $s . ' is no state, and is accepted');
    }
    $store = methodSource($item_model, 'store');
    $gate  = strpos($store, '&& !$this->canSetFormState((int) $data[\'state\']))');
    $check($gate !== false && $gate < strpos($store, '$item->bind(') , 'state: the save asks before the data is bound to the item');
    $check(strpos($store, 'if ($canEditState && isset($data[\'state\']) && ($isNew || (int) $data[\'state\'] !== (int) $item->state)') !== false, 'state: the state that the item has can be kept');
    $check(strpos($store, '$data[\'state\'] = $isNew ? 0 : $item->state;') !== false, 'state: a refused state leaves the item as it is, a new item unpublished');


    // 3. Categories of other extensions
    final class CatUser { public $id = 5; public function authorise($action, $asset) { return true; } }
    final class CatDb {
        public $queries = array();
        public function Quote($t) { return "'" . $t . "'"; }
        public function setQuery($q) { $this->queries[] = $q; return $this; }
        public function execute() { return true; }
    }
    Factory::$app = new class { public function getIdentity() { return new CatUser; } };
    $cat_model = $source('admin/models/category.php');
    eval('final class CategoryFixture { public $type_alias = "com_content.category"; public $option = "com_flexicontent"; public $_record = null; public $_db;
        public ' . methodSource($cat_model, 'isOtherExtensionCategory') . ' public ' . methodSource($cat_model, 'canEdit') . ' public ' . methodSource($cat_model, 'canEditState')
        . ' public ' . methodSource($cat_model, 'canDelete') . ' public ' . methodSource($cat_model, 'copyParams') . ' }');
    $m = new CategoryFixture; $m->_db = new CatDb;
    $row = static function ($extension, $id = 9) { return (object) array('id' => $id, 'extension' => $extension, 'created_user_id' => 5); };
    $check($m->canEdit($row('com_content')) && $m->canEditState($row('com_content')) && $m->canDelete($row('com_content')), 'category of Articles: a user with the rights is refused');
    foreach (array('com_weblinks', 'com_contact', 'com_banners', 'system', '') as $ext) {
        $check(!$m->canEdit($row($ext)) && !$m->canEditState($row($ext)) && !$m->canDelete($row($ext)), 'category of ' . json_encode($ext) . ': Articles rights let the user change it');
    }
    $check($m->canEdit($row('com_weblinks', 0)), 'a new record (no id) is judged by the rights only');
    $check(!$m->isOtherExtensionCategory((object) array('id' => 9)) && !$m->isOtherExtensionCategory(null), 'a record without the extension column is not judged by it');
    $m->copyParams(12, '{"a":1}');
    $check($m->_db->queries === array("UPDATE #__categories SET params = '{\"a\":1}' WHERE id = 12 AND extension = 'com_content'"), 'copy of settings: the target is a category of Articles: ' . json_encode($m->_db->queries));
    $list = methodSource($source('admin/models/base/baselist.php'), 'filterByPermission');
    $check(strpos($list, "foreach (\$this->hard_filters as \$hard_col => \$hard_val)") !== false && strpos($list, "\$hard_name = substr(strrchr('.' . \$hard_col, '.'), 1);") !== false
        && strpos($list, "\$query->where('c.' . \$this->_db->quoteName(\$hard_name) . ' = ' . \$this->_db->quote(\$hard_val));") !== false, 'state tasks: the rows are loaded within the part of the table that the list shows');
    $check(strpos($list, "\$cid_noauth   = \$this->hard_filters ? array_values(array_diff(array_map('intval', \$cid), array_map('intval', array_keys(\$rows)))) : array();") !== false,
        'state tasks: a posted id outside that part is refused like a row that the user may not change');
    foreach (array('a.extension' => 'extension', 'extension' => 'extension', 'c.state' => 'state') as $col => $name) {
        $check(substr(strrchr('.' . $col, '.'), 1) === $name, 'state tasks: column name of ' . $col);
    }
    $check(strpos($source('admin/models/categories.php'), "var \$hard_filters = array('a.extension' => FLEXI_CAT_EXTENSION);") !== false, 'the category manager is limited to the categories of Articles');


    // 4. CSV import: the item limit of the author
    final class flexicontent_db
    {
        public static $limits = array(), $authored = array(), $asked = array();
        public static function storeWithinAuthorQuotas($db, array $newItemsByAuthor, callable $store) {
            self::$asked[] = $newItemsByAuthor;
            foreach ($newItemsByAuthor as $author => $n) {
                $limit = self::$limits[$author] ?? 0;
                if ($limit > 0 && $n > $limit - (self::$authored[$author] ?? 0)) throw new \DomainException('limit ' . $limit, 403);
            }
            return $store();
        }
    }
    final class ImportUser { public $id = 31, $super = false; public function authorise($action, $asset = null) { return $action === 'core.admin' && $this->super; } }
    final class ImportModel { public $stored = array(), $error = ''; public function store($data, $a, $b, $importId) { $this->stored[] = $data['title']; return true; } public function setError($e) { $this->error = $e; } }
    eval('use Joomla\Database\DatabaseInterface; final class ImportFixture { public ' . methodSource($source('admin/controllers/import.php'), 'storeImportedItem') . ' }');
    $import_user = new ImportUser;
    Factory::$app = new class { public $user; public function getIdentity() { return $this->user; } };
    Factory::$app->user = $import_user;
    $import = static function (array $data, $isUpdate = false) { flexicontent_db::$asked = array(); $model = new ImportModel; $ok = (new ImportFixture)->storeImportedItem($model, $data, 'imp1', $isUpdate); return array($ok, $model->stored, $model->error, flexicontent_db::$asked); };
    flexicontent_db::$limits = array(31 => 2, 40 => 1); flexicontent_db::$authored = array(31 => 1, 40 => 1);
    $check($import(array('title' => 'One')) === array(true, array('One'), '', array(array(31 => 1))), 'import: a new item of the importing user below the limit is refused or not counted');
    flexicontent_db::$authored[31] = 2;
    $check($import(array('title' => 'Two')) === array(false, array(), 'limit 2', array(array(31 => 1))), 'import: a new item over the limit of the importing user is stored');
    $check($import(array('title' => 'For 40', 'created_by' => '40')) === array(false, array(), 'limit 1', array(array(40 => 1))), 'import: the limit of the author named in the file is not applied');
    $check($import(array('title' => 'For 41', 'created_by' => 41)) === array(true, array('For 41'), '', array(array(41 => 1))), 'import: an author without a limit is refused');
    $check($import(array('title' => 'Update', 'id' => 7), true) === array(true, array('Update'), '', array()), 'import: an update of an existing item is counted as a new item');
    $import_user->super = true;
    $check($import(array('title' => 'By a Super User')) === array(true, array('By a Super User'), '', array()), 'import: a Super User is limited');
    $loop = $source('admin/controllers/import.php');
    $check(substr_count($loop, '$itemmodel->store($data, true, null, $importId)') === 1 && strpos($loop, 'elseif (!$this->storeImportedItem($itemmodel, $data, $importId, !empty($isUpdate)))') !== false, 'import: every row is stored through the limit');
    $check(strpos(methodSource($source('admin/controllers/items.php'), 'storeWithinAuthorQuotas'), 'return flexicontent_db::storeWithinAuthorQuotas($db, $newItemsByAuthor, $store);') !== false, 'item form and batch copy use the same limit code');


    if ($failures) {
        fwrite(STDERR, implode("\n", $failures) . "\n" . count($failures) . ' of ' . $checks . " checks failed\n");
        exit(1);
    }
    echo $checks . " checks passed\n";
}
