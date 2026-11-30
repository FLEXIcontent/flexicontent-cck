<?php
/** Standalone: php _tools/tests/category-association-propagation.php */
namespace Joomla\CMS {
    class Factory {
        public static $db;
        public static $user;
        public static function getDbo() { return self::$db; }
        public static function getContainer() {
            return new class { public function get($id) { return Factory::$db; } };
        }
        public static function getUser() { return self::$user; }
        public static function getApplication() {
            return new class { public function getIdentity() { return Factory::$user; } };
        }
    }
}
namespace Joomla\CMS\Component {
    class ComponentHelper {
        public static $versioning = true;
        public static function getParams($component) { return new self; }
        public function get($key, $default) { return self::$versioning; }
    }
}
namespace Joomla\CMS\Table {
    // The assets table: asset name => parent asset id
    class Asset {
        public static $parents = array();
        public static $stored = array();
        public $parent_id = 0;
        private $name;
        private $location;
        public function __construct($db) {}
        public function loadByName($name) {
            if (!isset(self::$parents[$name])) return false;
            $this->name = $name;
            $this->parent_id = self::$parents[$name];
            return true;
        }
        public function setLocation($referenceId, $position) { $this->location = array($referenceId, $position); }
        public function store() {
            if ($this->location[1] !== 'last-child') throw new \RuntimeException('Unexpected asset position');
            self::$parents[$this->name] = $this->location[0];
            self::$stored[] = $this->name;
            return true;
        }
    }
}
namespace {
    define('_JEXEC', 1);
    require __DIR__ . '/../../site/classes/helpers/db.php';

    class AssociationUser {
        public $id = 7;
        public $edit = true;
        public $editOwn = false;
        public $publish = true;
        public $publishOwn = false;
        public $approve = false;
        public function authorise($action, $asset) {
            if ($action === 'flexicontent.autoapprovechanges' && $asset === 'com_flexicontent') return $this->approve;
            if ($asset !== 'com_content.article.2') throw new \RuntimeException('Wrong target asset');
            return array('core.edit' => $this->edit, 'core.edit.own' => $this->editOwn,
                'core.edit.state' => $this->publish, 'core.edit.state.own' => $this->publishOwn)[$action];
        }
    }
    class AssociationDatabase {
        public $query;
        public $target;
        public $relations = array(30, 31);
        public $writes = 0;
        public $fallback = false;
        public $tmpCatid;
        public function __construct() { $this->target = (object) array('catid'=>30, 'created_by'=>8, 'checked_out'=>0, 'state'=>1); }
        public function setQuery($q) { $this->query = $q; return $this; }
        public function quote($s) { return "'" . $s . "'"; }
        public function qn($s) { return '`' . $s . '`'; }
        // Category N has asset 100 + N
        public function loadResult() {
            if (preg_match('/asset_id FROM #__categories WHERE id = (\d+)/', $this->query, $m)) return 100 + (int) $m[1];
            // The source main category is 10; preserve the actual target value.
            if (strpos($this->query, 'catid FROM #__content WHERE id = 2') !== false) return $this->target->catid ?? null;
            return 10;
        }
        public function loadColumn() { return strpos($this->query, 'itemid = 1') !== false ? array(10, 11) : $this->relations; }
        public function loadObject() { return $this->target ? clone $this->target : null; }
        public function loadObjectList() {
            $rows = array((object) array('src_id'=>10, 'id'=>20, 'language'=>'fr-FR'));
            if (!$this->fallback) $rows[] = (object) array('src_id'=>11, 'id'=>21, 'language'=>'fr-FR');
            return $rows;
        }
        public function execute() {
            $this->writes++;
            if (preg_match('/^UPDATE #__flexicontent_items_tmp SET catid = (\d+)/', $this->query, $m)) $this->tmpCatid = (int) $m[1];
            elseif (preg_match('/SET catid = (\d+)/', $this->query, $m)) $this->target->catid = (int) $m[1];
            elseif (strpos($this->query, 'DELETE') === 0) $this->relations = array();
            elseif (strpos($this->query, 'INSERT') === 0) {
                preg_match_all('/\((\d+),2\)/', $this->query, $m);
                $this->relations = array_map('intval', $m[1]);
                sort($this->relations);
            } else throw new \RuntimeException('Unexpected write: ' . $this->query);
        }
    }
    class AssociationHelper extends flexicontent_db {
        public static $flags;
        public static $reindexed = [];
        protected static function reindexAssociatedArticle($id) { self::$reindexed[] = $id; }
        public static function getCategoriesUntranslatable() { return self::$flags; }
        public static function getLangAssocs($ids, $config = null) {
            return array(1 => array(1 => (object) array('language'=>'en-GB'), 2 => (object) array('language'=>'fr-FR')));
        }
    }
    $checks = 0;
    function same($expected, $actual, $label) {
        global $checks;
        $checks++;
        if ($expected !== $actual) throw new \RuntimeException($label . ': ' . var_export($actual, true));
    }
    function resetCase($main = true, $secondary = true) {
        \Joomla\CMS\Factory::$db = new AssociationDatabase;
        \Joomla\CMS\Factory::$user = new AssociationUser;
        AssociationHelper::$reindexed = [];
        AssociationHelper::$flags = array('main'=>$main, 'secondary'=>$secondary);
        // The target item's asset is under its category 30
        \Joomla\CMS\Table\Asset::$parents = array('com_content.article.2' => 130);
        \Joomla\CMS\Table\Asset::$stored = array();
        return \Joomla\CMS\Factory::$db;
    }
    $assets = \Joomla\CMS\Table\Asset::class;
    foreach (array(array(false,false),array(true,false),array(false,true),array(true,true)) as $flags) {
        $db = resetCase($flags[0], $flags[1]);
        $updated = AssociationHelper::propagateCategoriesToAssocs(1);
        $main = $flags[0] ? 20 : 30;
        $cats = array($main, $flags[1] ? 21 : 31); sort($cats);
        same($main, $db->target->catid, 'main flag');
        same($cats, $db->relations, 'independent secondary flag');
        same($flags[0] || $flags[1] ? array(2) : array(), $updated, 'updated IDs');
        same($flags[0] ? 20 : null, $db->tmpCatid, 'temporary item data follows the main category');
        same($main + 100, $assets::$parents['com_content.article.2'], 'asset follows the main category');
        same($flags[0] ? array('com_content.article.2') : array(), $assets::$stored, 'asset stored only when the main category changes');
    }
    // Asset already under the new main category: not stored again
    $db = resetCase(true, false); $assets::$parents['com_content.article.2'] = 120;
    AssociationHelper::propagateCategoriesToAssocs(1);
    same(array(), $assets::$stored, 'asset already in place');
    // Missing asset row: categories still propagate
    $db = resetCase(true, false); $assets::$parents = array();
    same(array(2), AssociationHelper::propagateCategoriesToAssocs(1), 'missing asset still updated');
    same(20, $db->target->catid, 'missing asset main category');
    same([2], AssociationHelper::$reindexed, 'updated translation gets its own Finder notification');
    foreach (array('denied','own-not-owner','guest-own','other-checkout','missing') as $case) {
        $db = resetCase(); $user = \Joomla\CMS\Factory::$user;
        if ($case === 'denied' || $case === 'own-not-owner') $user->edit = false;
        if ($case === 'own-not-owner') $user->editOwn = true;
        if ($case === 'guest-own') { $user->id = 0; $user->edit = false; $user->editOwn = true; $db->target->created_by = 0; }
        if ($case === 'other-checkout') $db->target->checked_out = 8;
        if ($case === 'missing') $db->target = null;
        $before = serialize(array($db->target, $db->relations));
        same(array(), AssociationHelper::propagateCategoriesToAssocs(1), $case . ' skipped');
        same(0, $db->writes, $case . ' no writes');
        same($before, serialize(array($db->target, $db->relations)), $case . ' unchanged');
        same(array(), $assets::$stored, $case . ' asset unchanged');
    }
    foreach (array('own','self-checkout') as $case) {
        $db = resetCase(); $user = \Joomla\CMS\Factory::$user;
        if ($case === 'own') { $user->edit = false; $user->editOwn = true; $db->target->created_by = $user->id; }
        else $db->target->checked_out = $user->id;
        same(array(2), AssociationHelper::propagateCategoriesToAssocs(1), $case . ' allowed');
        same(array(20,21), $db->relations, $case . ' categories');
    }
    $db = resetCase(); $db->fallback = true;
    AssociationHelper::propagateCategoriesToAssocs(1);
    same(array(11,20), $db->relations, 'unassociated category fallback');
    $db = resetCase();
    same(array(), AssociationHelper::propagateCategoriesToAssocs(0), 'invalid source');
    same(0, $db->writes, 'invalid source no writes');
    $db = resetCase();
    $user = \Joomla\CMS\Factory::$user;
    $user->publish = false;
    same(array(), AssociationHelper::propagateCategoriesToAssocs(1), 'published translation awaits an approver');
    same(0, $db->writes, 'pending approval preserves live data');
    $user->publishOwn = true;
    same(false, AssociationHelper::canEditAssocItem(2, $user), 'own publishing requires ownership');
    $db->target->created_by = $user->id;
    same(true, AssociationHelper::canEditAssocItem(2, $user), 'owner may publish their translation');
    $user->publishOwn = false;
    $user->approve = true;
    same(true, AssociationHelper::canEditAssocItem(2, $user), 'automatic approval permits synchronization');
    $user->approve = false;
    $db->target->state = -4;
    same(true, AssociationHelper::canEditAssocItem(2, $user), 'draft translation accepts an edit');
    $db->target->state = 1;
    \Joomla\CMS\Component\ComponentHelper::$versioning = false;
    same(true, AssociationHelper::canEditAssocItem(2, $user), 'unversioned site permits ordinary edits');
    same(array(), AssociationHelper::propagateCategoriesToAssocs(1), 'published main category cannot change without publication rights when versioning is off');
    $user->approve = true;
    same(array(), AssociationHelper::propagateCategoriesToAssocs(1), 'auto approval alone does not permit a live main category move');
    $user->publish = true;
    same(array(2), AssociationHelper::propagateCategoriesToAssocs(1), 'publisher can move the unversioned translation');
    echo "$checks passed\n";
}
