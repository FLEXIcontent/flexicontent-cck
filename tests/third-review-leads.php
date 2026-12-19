<?php
/**
 * Third review: the leads of the re-check of 30 November 2026, and the CSV export and feed of a list that shows items
 * the visitor may not view.
 *
 *  1. Text filter of the lists: a longest text, and a largest number of short words that are searched as whole words
 *  2. "Does the index hold this word?" is asked of the items that the visitor may view
 *  3. Permissions posted with the type and field forms are stored only for users who may change permissions
 *  4. A guest's own file is a file of the guest's session; a link that a guest adds is tied to the session
 *  5. A layout name is the name of one folder
 *  6. Relation field: the items that the user may relate
 *  7. CSV export, feed, Smart Search message, language associations of a new item that is not created
 *
 * Runs the real methods with stand-ins for Joomla and the database.
 */
namespace Joomla\String {
    class StringHelper
    {
        public static function strlen($text) { return mb_strlen((string) $text, 'UTF-8'); }
        public static function substr($text, $start, $length = null) { return mb_substr((string) $text, $start, $length, 'UTF-8'); }
        public static function strtolower($text) { return mb_strtolower((string) $text, 'UTF-8'); }
    }
}

namespace Joomla\Registry {
    class Registry
    {
        public $data;
        public function __construct($data = null) { $this->data = $data; }
    }
}

namespace Joomla\CMS\Component {
    final class ComponentHelper {
        public static $textSearch = true;
        public static function getParams($component) { return new self; }
        public function get($key, $default = null) { return $key === 'frontend_text_search' ? self::$textSearch : $default; }
    }
}

namespace Joomla\CMS\Language {
    class Text
    {
        public static function _($key) { return $key; }
        public static function sprintf($key, ...$args) { return $key . '|' . implode('|', $args); }
    }
}

namespace Joomla\CMS {
    class Factory
    {
        public static $app;
        public static $db;

        public static function getApplication() { return self::$app; }
        public static function getDate($when = 'now') { return new class { public function toSql() { return '2026-12-01 10:00:00'; } }; }

        public static function getContainer()
        {
            return new class {
                public function get($name) { return Factory::$db; }
            };
        }
    }
}

namespace {
    define('_JEXEC', 1);
    define('DS', DIRECTORY_SEPARATOR);

    use Joomla\CMS\Factory;

    $root = dirname(__DIR__);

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

    /** The database: it records every query and answers through $answer($query, $kind) */
    final class DbFixture
    {
        public $queries = array();
        public $answer;
        private $query;
        public function getPrefix() { return 'jos_'; }
        public function getNullDate() { return '0000-00-00 00:00:00'; }
        public function escape($text, $extra = false) { return $extra ? addcslashes(addslashes($text), '%_') : addslashes($text); }
        public function quote($text, $escape = true) { return "'" . ($escape ? addslashes($text) : $text) . "'"; }
        public function setQuery($query, $offset = 0, $limit = 0) {
            $this->query = (string) $query;
            if (strpos($this->query, self::CATEGORIES_SQL) !== 0) $this->queries[] = $this->query;
            return $this;
        }
        /**
         * The article categories, which flexicontent_security::viewableCategoryIdList() reads once (not recorded in $queries):
         * 3 holds 4 (both viewable), 6 (unpublished) which holds 7, and 8 (a view level that the visitor lacks)
         */
        const CATEGORIES_SQL = 'SELECT c.id, c.lft, c.rgt, c.published, c.access FROM #__categories AS c';
        public function loadObjectList($key = null) {
            if (strpos($this->query, self::CATEGORIES_SQL) !== 0) return ($this->answer)($this->query, 'objects');
            return array_map(static function ($c) { return (object) array_combine(array('id', 'lft', 'rgt', 'published', 'access'), $c); },
                array(array(3, 1, 10, 1, 1), array(4, 2, 3, 1, 1), array(6, 4, 7, 0, 1), array(7, 5, 6, 1, 1), array(8, 8, 9, 1, 9)));
        }
        public function loadObject() { return ($this->answer)($this->query, 'object'); }
        public function loadResult() { return ($this->answer)($this->query, 'result'); }
        public function loadAssocList($key = null, $column = null) { return ($this->answer)($this->query, 'list'); }
        public function loadColumn() { return ($this->answer)($this->query, 'column'); }
    }

    final class UserFixture
    {
        public $id;
        public $levels;
        public function __construct($id, array $levels) { $this->id = $id; $this->levels = $levels; }
        public function getAuthorisedViewLevels() { return $this->levels; }
        public function authorise($action, $asset = null) { return false; }
    }

    final class AppFixture
    {
        public $input;
        public $client = 'site';
        public $user;
        public $session_id = 'session-a';
        public $messages = array();
        public array $request = array('option' => 'com_flexicontent');

        public function __construct()
        {
            $this->user  = new UserFixture(0, array(1));
            $this->input = new class($this) {
                private $app;
                public function __construct($app) { $this->app = $app; }
                public function get($name, $default = null, $filter = 'cmd') { return $this->app->request[$name] ?? $default; }
                public function getString($name, $default = '') { return $this->get($name, $default); }
            };
        }

        public function isClient($name) { return $name === $this->client; }
        public function getIdentity() { return $this->user; }
        public function getUserState($key, $default = null) { return 4; }
        public function get($name, $default = null) { return $name === 'secret' ? 'site-secret' : $default; }
        public function getSession() { $id = $this->session_id; return new class($id) { private $id; public function __construct($id) { $this->id = $id; } public function getId() { return $this->id; } }; }
        public function enqueueMessage($message, $type = 'message') { $this->messages[] = array($type, $message); }
    }

    final class FlexicontentFields
    {
        public static function getLangHandler($tag, $hasHandlerOnly = false) { return null; }
    }

    require $root . '/site/classes/helpers/db.php';

    $app = Factory::$app = new AppFixture;
    $db  = Factory::$db  = new DbFixture;

    // The items table is MyISAM (shortest indexed word: 4 characters) and small. The words of $visible are in items that
    // the visitor may view, the words of $hidden only in items that the visitor may not view
    $visible = array('tonight', 'sauce');
    $hidden  = array('merger', 'salary');
    $db->answer = function ($query, $kind) use (&$visible, &$hidden) {
        if (strpos($query, 'SHOW VARIABLES') !== false) return (object) array('Value' => 4);
        if (strpos($query, 'DATA_LENGTH') !== false) return 1000000;
        if (strpos($query, 'information_schema') !== false) return array('jos_flexicontent_items_ext' => 'myisam', 'jos_flexicontent_items_tmp' => 'myisam', 'jos_flexicontent_advsearch_index' => 'innodb');
        if (preg_match('/AGAINST \(["\']\+(.*?)(\*?)["\'] IN BOOLEAN MODE\)/u', $query, $m)) {
            $words = strpos($query, 'EXISTS (SELECT 1 FROM #__content AS vi') !== false ? $visible : array_merge($visible, $hidden);
            foreach ($words as $word) {
                if ($m[2] === '*' ? strpos($word, mb_strtolower($m[1])) === 0 : $word === mb_strtolower($m[1])) {
                    return $kind === 'result' ? 1 : array(array('search_index' => $word));
                }
            }
            return $kind === 'result' ? null : array();
        }
        throw new RuntimeException('unexpected query: ' . $query);
    };


    // 1. Text filter of the lists
    $check(flexicontent_db::SEARCH_TEXT_MAX_CHARS === 200 && flexicontent_db::WHOLE_WORD_MAX_WORDS === 10, 'filter: the limits are 200 characters and 10 short words');
    $check(flexicontent_db::limitSearchText('pasta tonight') === 'pasta tonight', 'filter: a short text is not changed');
    $check(flexicontent_db::limitSearchText(str_repeat('ab ', 300)) === substr(str_repeat('ab ', 300), 0, 200), 'filter: a long text is cut to 200 characters');
    $check(mb_strlen(flexicontent_db::limitSearchText(str_repeat('é', 500)), 'UTF-8') === 200, 'filter: the length is counted in characters');
    $check(flexicontent_db::limitSearchText(null) === '', 'filter: no text');
    foreach (array('site/models/category.php', 'site/models/tags.php', 'site/models/favourites.php') as $model) {
        $check(substr_count($source($model), 'flexicontent_db::limitSearchText(') === 1, 'filter: ' . $model . ' cuts the text of its filter');
    }

    $short_words = array('ab', 'cd', 'ef', 'gh', 'ij', 'kl', 'mn', 'op', 'qr', 'st', 'uv', 'wx', 'yz', 'ba');
    $app->client = 'administrator';
    foreach (array('all', 'any') as $phrase) {
        $search = flexicontent_db::getFulltextSearch($phrase, implode(' ', $short_words), $short_words, 'ie.search_index');
        $check(substr_count($search['match'], ' REGEXP ') === 10, $phrase . ' words: 10 of 14 short words get a whole-word condition');
        $check($search['skippedwords'] === array('uv', 'wx', 'yz', 'ba'), $phrase . ' words: the other short words are named as not searched');
        $check(strpos($search['match'], 'uv') === false, $phrase . ' words: a word over the limit is in no condition');
    }
    $check(count($search['hits']) === 10, 'any word: one relevance column per searched word, not per typed word');
    $search = flexicontent_db::getFulltextSearch('all', 'ab cd tonight', array('ab', 'cd', 'tonight'), 'ie.search_index');
    $check(substr_count($search['match'], ' REGEXP ') === 2 && $search['skippedwords'] === array(), 'all words: a text under the limit is searched as before');
    $search = flexicontent_db::getFulltextSearch('exact', implode(' ', $short_words), $short_words, 'ie.search_index');
    $check(substr_count($search['match'], ' REGEXP ') === 1 && $search['skippedwords'] === array(), 'exact phrase: one condition for the phrase, nothing left out');
    $check(substr_count(flexicontent_db::getTitleRelevance('all', implode(' ', $short_words), $short_words), ' REGEXP ') === 10, 'title relevance: 10 of 14 short words count');
    $terms = array();
    foreach ($short_words as $word) $terms[] = array('quoted' => null, 'word' => $word);
    $check(substr_count(flexicontent_db::getQuotedFulltextCondition('ie.search_index', $terms, 'all'), ' REGEXP ') === 10, 'text with a quoted phrase: 10 of 14 short words are searched');


    // 2. The index is asked about the items that the visitor may view
    $app->client = 'site';
    $app->user   = new UserFixture(0, array(1, 5));
    $condition   = flexicontent_db::getVisibleIndexRowCondition('flexicontent_items_ext', 'si');
    $check(strpos($condition, ' AND EXISTS (SELECT 1 FROM #__content AS vi') === 0, 'visible rows: an extra condition on the item of the row');
    foreach (array(
        'vi.id = si.item_id' => 'the item of the index row',
        'vi.state IN (1, -5)' => 'published',
        "(vi.publish_up IS NULL OR vi.publish_up <= '2026-12-01 10:00:00')" => 'started',
        "(vi.publish_down IS NULL OR vi.publish_down < '1000-01-01 00:00:00' OR vi.publish_down >= '2026-12-01 10:00:00')" => 'not ended',
        'vi.access IN (0,1,5)' => 'the level of the item',
        '(vty.id IS NULL OR (vty.published = 1 AND vty.access IN (0,1,5)))' => 'the content type',
        // The categories of the fixture whose whole path is published and viewable: as ids, not as a sub-query per index row
        'vi.catid IN (3,4)' => 'the main category with its parents',
    ) as $part => $what) {
        $check(strpos($condition, $part) !== false, 'visible rows: ' . $what);
    }
    $check(strpos($condition, '0000-00-00') === false, 'visible rows: the zero date is not written into the query (MySQL 8 with NO_ZERO_DATE refuses it)');
    $check(strpos(flexicontent_db::getVisibleIndexRowCondition('flexicontent_items_tmp', 'si'), 'vi.id = si.id AND') !== false, 'visible rows: the titles table has the item id as id');
    $check(strpos(flexicontent_db::getVisibleIndexRowCondition('flexicontent_advsearch_index', 'x'), 'vi.id = x.item_id AND') !== false, 'visible rows: the advanced index has item_id');
    // The basic index that has a row per field: the field of the row has to be a field of the visitor too
    $per_field = flexicontent_db::getVisibleIndexRowCondition('flexicontent_basicsearch_index', 'si');
    $field_of_visitor = ' AND EXISTS (SELECT 1 FROM #__flexicontent_fields AS vf WHERE vf.id = si.field_id AND vf.published = 1 AND vf.issearch IN (1,2) AND vf.access IN (0,1,5))';
    $check(strpos($per_field, ' AND EXISTS (SELECT 1 FROM #__content AS vi') === 0 && strpos($per_field, 'vi.id = si.item_id AND') !== false
        && substr($per_field, -strlen($field_of_visitor)) === $field_of_visitor, 'visible rows: a row of the per-field index is a row of a viewable item and of a field of the visitor');
    foreach (array('flexicontent_items_ext', 'flexicontent_items_tmp', 'flexicontent_advsearch_index', 'content') as $other) {
        $check(strpos(flexicontent_db::getVisibleIndexRowCondition($other, 'si'), 'flexicontent_fields') === false, 'visible rows: ' . $other . ' has no field condition');
    }
    $app->client = 'administrator';
    $check(flexicontent_db::getVisibleIndexRowCondition('flexicontent_items_ext', 'si') === '', 'visible rows: no condition outside the site application');

    $ask = function ($words, $client) use ($app, $db) {
        $app->client = $client;
        $db->queries = array();
        $stop = $short = array();
        $kept = flexicontent_db::removeInvalidWords($words, $stop, $short);
        return array($kept, $stop, $db->queries);
    };
    list($kept, $stop, $queries) = $ask(array('tonight', 'merger', 'salary', 'sauce', 'zzzzqqqq'), 'site');
    $check($kept === array('tonight', 'sauce'), 'word check, site: the words of viewable items are searched');
    $check($stop === array('merger', 'salary', 'zzzzqqqq'), 'word check, site: a word that only items out of view have is treated as a word that no item has');
    $check(count($queries) === 5 && count(array_filter($queries, static function ($q) { return strpos($q, 'EXISTS (SELECT 1 FROM #__content AS vi') !== false && substr($q, -8) === ' LIMIT 1'; })) === 5,
        'word check, site: every lookup has the condition');
    list($kept, $stop, $queries) = $ask(array('tonight', 'merger'), 'administrator');
    $check($kept === array('tonight', 'merger') && $stop === array() && strpos($queries[0], 'EXISTS') === false, 'word check, back end: all rows, as before');

    // The parts of a word with punctuation, on InnoDB: the same question
    $app->client = 'site'; $db->queries = array();
    $parts = flexicontent_db::getBooleanSearchWords(array('merger-tonight'), 'flexicontent_advsearch_index');
    $lookups = array_values(array_filter($db->queries, static function ($q) { return strpos($q, 'AGAINST') !== false; }));
    $check($lookups && count(array_filter($lookups, static function ($q) { return strpos($q, 'vi.id = si.item_id') !== false; })) === count($lookups),
        'word parts, site: every lookup has the condition');
    $check(!in_array('merger', $parts, true) && in_array('tonight', $parts, true), 'word parts, site: a part that only items out of view have is left out');
    $app->client = 'administrator';


    // 3. Permissions posted with the type and field forms
    final class FlexicontentHelperPerm
    {
        public static $can = false;
        public static function getPerm() { return (object) array('CanRights' => self::$can, 'CanConfig' => self::$can); }
    }
    eval('final class RecordModelFixture { public ' . methodSource($source('admin/models/base/base.php'), '_prepareBind') . ' }');
    $bind = function ($can, $data) {
        FlexicontentHelperPerm::$can = $can;
        $record = (object) array('id' => 7);
        (new RecordModelFixture)->_prepareBind($record, $data);
        return $data;
    };
    $rules = array('flexicontent.editfield' => array(2 => 1));
    $posted = array('id' => 7, 'label' => 'Price', 'rules' => $rules);
    $check(!array_key_exists('rules', $bind(false, $posted)), 'rules: posted rules of a user who may not change permissions are left out');
    $check($bind(false, $posted) === array('id' => 7, 'label' => 'Price'), 'rules: the other posted values are kept');
    $check($bind(true, $posted)['rules'] === $rules, 'rules: a user who may change permissions saves them');
    $check($bind(false, array('id' => 7, 'label' => 'Price')) === array('id' => 7, 'label' => 'Price'), 'rules: a form without rules is not changed');
    $check(!array_key_exists('rules', $bind(false, array('id' => 0, 'label' => 'New', 'rules' => $rules))), 'rules: also for a new record');
    foreach (array('admin/models/field.php', 'admin/models/type.php') as $model) {
        $check(strpos(methodSource($source($model), '_prepareBind'), 'parent::_prepareBind($record, $data);') !== false, 'rules: ' . $model . ' runs the shared preparation');
    }
    $type_form = $source('admin/views/type/tmpl/default.php');
    $check(preg_match('/<\?php if \(\$this->perms->CanConfig\) :[^\n]*\n\t<!-- Permissions tab -->.*?getInput\(\'rules\'\).*?<\?php endif; \?>/s', $type_form) === 1, 'rules: the type form shows the permissions tab to these users only');


    // 4. A guest's own file
    $marker = function ($session) use ($app) { $app->session_id = $session; return flexicontent_security::guestUploadMarker($app); };
    $mine   = json_encode(array('guest_upload' => $marker('session-a')));
    $theirs = json_encode(array('guest_upload' => $marker('session-b')));
    $app->session_id = 'session-a';
    $guest  = new UserFixture(0, array(1));
    $member = new UserFixture(42, array(1, 2));
    $file   = function ($uploaded_by, $attribs = '') { return (object) array('id' => 9, 'uploaded_by' => $uploaded_by, 'attribs' => $attribs); };
    $check(flexicontent_security::isOwnFileRecord($file(42), $member, $app), 'own file: the upload of a user');
    $check(!flexicontent_security::isOwnFileRecord($file(43), $member, $app), 'own file: not the upload of another user');
    $check(!flexicontent_security::isOwnFileRecord($file(0, $mine), $member, $app), 'own file: not a guest upload for a user, also after logging in');
    $check(flexicontent_security::isOwnFileRecord($file(0, $mine), $guest, $app), 'own file: the upload of the guest session');
    $check(!flexicontent_security::isOwnFileRecord($file(0, $theirs), $guest, $app), 'own file: not the upload of another guest');
    $check(!flexicontent_security::isOwnFileRecord($file(0, ''), $guest, $app) && !flexicontent_security::isOwnFileRecord($file(0, '{}'), $guest, $app), 'own file: not a file without uploader and without session');
    $check(!flexicontent_security::isOwnFileRecord($file(42, $mine), $guest, $app), 'own file: not the file of a user for a guest');
    $check(!flexicontent_security::isOwnFileRecord((object) array('uploaded_by' => 0), $guest, $app) && !flexicontent_security::isOwnFileRecord(null, $guest, $app), 'own file: no record, no attribs');
    foreach (array('plugins/flexicontent_fields/file/file.php', 'plugins/flexicontent_fields/mediafile/mediafile.php') as $plugin) {
        $text = $source($plugin);
        $check(strpos($text, "authorise('flexicontent.editownfile', 'com_flexicontent') && flexicontent_security::isOwnFileRecord(\$row, \$_user)") !== false
            && strpos($text, '(int) $row->uploaded_by === (int) $_user->id') === false, 'own file: ' . basename($plugin) . ' uses the rule for the file properties');
    }
    $addurl = methodSource($source('admin/controllers/filemanager.php'), 'addurl');
    $check(preg_match('/if \(!\$user->get\(\'id\'\)\)\s*\{\s*\$fileObj->attribs = json_encode\(array\(\'guest_upload\' => flexicontent_security::guestUploadMarker\(/', $addurl) === 1
        && strpos($addurl, 'guestUploadMarker') < strpos($addurl, 'insertObject('), 'guest link: a link that a guest adds is tied to the session before it is stored');


    // 5. A layout name is the name of one folder
    $tmpl = $source('site/classes/helpers/tmpl.php');
    eval('final class flexicontent_tmpl { public static $validated = array(); static ' . methodSource($tmpl, 'isLayoutName') . 'static ' . methodSource($tmpl, 'mergeLayoutParams')
        . ' static function validateLayoutData($raw, $params, $layout) { self::$validated[] = $layout->name; return array("columns" => 2); } }');
    $merge = function ($name, $type = 'item') {
        flexicontent_tmpl::$validated = array();
        $record = (object) array('attribs' => new stdClass);
        $param  = $type === 'item' ? 'ilayout' : 'clayout';
        $data   = array('attribs' => array($param => $name, 'layouts' => array((string) $name => array('columns' => 2))));
        $result = flexicontent_tmpl::mergeLayoutParams($record, $data, array('params_fset' => 'attribs', 'layout_type' => $type));
        return array($result, $data['attribs'][$param], flexicontent_tmpl::$validated);
    };
    $check($merge('grid') === array(array('columns' => 2), 'grid', array('grid')), 'layout: the name of a folder is stored with its parameters');
    $check($merge('items-tabbed', 'category') === array(array('columns' => 2), 'items-tabbed', array('items-tabbed')), 'layout: also for a category');
    foreach (array('../grid', '..', 'grid/../../x', 'a\\b', '/etc', 'c:grid') as $name) {
        $check($merge($name) === array(array(), '', array()), 'layout: ' . $name . ' is not stored and no file is looked up for it');
    }
    $check($merge('') === array(array(), '', array()), 'layout: no name means the layout of the type, as before');
    $validate = methodSource($tmpl, 'validateLayoutData');
    $check(strpos($validate, 'self::isLayoutName($layout->name)') !== false && strpos($validate, 'self::isLayoutName($layout->name)') < strpos($validate, '$layout->path ='), 'layout: the name is checked before the path of its file is made');
    $render = methodSource($source('site/classes/helpers/html.php'), 'renderItem');
    $check(strpos($render, 'if (!flexicontent_tmpl::isLayoutName($ilayout))') !== false && strpos($render, 'isLayoutName($ilayout)') < strpos($render, 'include '), 'layout: the item renderer checks a stored name before it includes the template');


    // 6. Relation field: the items that the user may relate
    $relation = $source('plugins/flexicontent_fields/relation/relation.php');
    eval('use Joomla\CMS\Factory; final class RelationFixture { public $cats = array(); '
        . 'protected function getAllowedCategories($field) { return $this->cats; } '
        . 'protected static ' . methodSource($relation, 'relatedItemId')
        . 'public ' . methodSource($relation, 'getSelectableItemIds') . '}');
    final class ParamsFixture
    {
        public $values;
        public function __construct(array $values = array()) { $this->values = $values; }
        public function get($key, $default = null) { return $this->values[$key] ?? $default; }
    }

    $app->client = 'site';
    $app->user   = new UserFixture(42, array(1, 5));
    $selectable  = function (array $ids, array $cats, array $params = array(), array $in_field = array('300:4'), array $offered = array(301)) use ($db) {
        $db->queries = array();
        $db->answer  = function ($query, $kind) use ($in_field, $offered) {
            if (strpos($query, 'FROM #__flexicontent_fields_item_relations AS r') !== false) return $in_field;
            if (strpos($query, 'SELECT DISTINCT i.id FROM #__content AS i') === 0) return $offered;
            throw new RuntimeException('unexpected query: ' . $query);
        };
        $fixture = new RelationFixture;
        $fixture->cats = $cats;
        $field = (object) array('id' => 12, 'parameters' => new ParamsFixture($params));
        $keep  = $fixture->getSelectableItemIds($field, $ids, (object) array('id' => 9, 'created_by' => 77));
        return array(array_keys($keep), $db->queries);
    };

    list($keep, $queries) = $selectable(array(300, 301, 302), array(4, 5));
    $check($keep === array(300, 301), 'relation: kept are an item that is a value of the field already and an item that the selector offers');
    $check($queries[0] === "SELECT DISTINCT r.value FROM #__flexicontent_fields_item_relations AS r WHERE r.field_id = 12"
        . " AND (r.value = '300' OR r.value LIKE '300:%' OR r.value = '301' OR r.value LIKE '301:%' OR r.value = '302' OR r.value LIKE '302:%')", 'relation: the values of this field are asked first');
    foreach (array(
        'i.id IN (301,302)' => 'only the items that are not values yet',
        'rel.catid IN (4,5)' => 'a category of the scope of the field',
        'i.access IN (0,1,5)' => 'the level of the item',
        '(ty.id IS NULL OR (ty.published = 1 AND ty.access IN (0,1,5)))' => 'the content type',
        'i.catid IN (3,4)' => 'the main category with its parents',
        'i.state IN (1, -5)' => 'published items, by default',
    ) as $part => $what) {
        $check(strpos($queries[1], $part) !== false, 'relation, selector rule: ' . $what);
    }
    $check(strpos($queries[1], 'created_by') === false, 'relation, selector rule: no owner limit by default');
    list(, $queries) = $selectable(array(301), array(4), array('onlypublished' => 0));
    $check(strpos($queries[1], 'i.state') === false, 'relation, selector rule: any state when the field allows it');
    list(, $queries) = $selectable(array(301), array(4), array('ownedbyuser' => 1));
    $check(strpos($queries[1], 'i.created_by = 42') !== false, 'relation, selector rule: items of the user');
    list(, $queries) = $selectable(array(301), array(4), array('ownedbyuser' => 2));
    $check(strpos($queries[1], 'i.created_by = 77') !== false, 'relation, selector rule: items of the author of the item');
    list($keep, $queries) = $selectable(array(300, 301), array());
    $check($keep === array(300) && count($queries) === 1, 'relation: a user with no category of the scope may add no new item');
    list($keep, $queries) = $selectable(array(300), array(4));
    $check($keep === array(300) && count($queries) === 1, 'relation: no second question when every item is a value already');
    list($keep, $queries) = $selectable(array('301 OR 1=1', 'x', -3, 0), array(4, '5) OR (1=1'), array(), array(), array(301));
    $check(strpos($queries[1], 'i.id IN (301,-3)') !== false && strpos($queries[1], 'rel.catid IN (4,5)') !== false && strpos(implode(' ', $queries), '1=1') === false, 'relation: ids and categories reach the query as numbers');
    $save = methodSource($relation, 'onBeforeSaveField');
    $check(strpos($save, "\$post = \$this->keepSelectableItems(\$field, \$post, \$item);") !== false, 'relation: the save applies the rule to the posted items');
    $check(strpos($source('plugins/flexicontent_fields/relation/en-GB.plg_flexicontent_fields_relation.ini'), 'FLEXI_RIFLD_ITEMS_NOT_SELECTABLE="') !== false, 'relation: the message for left-out items has a text');


    // 7. CSV export and feed of a list that shows items the visitor may not view
    $csv = $source('site/views/category/view.csv.php');
    $check(preg_match('/foreach\(\$items as \$item\)\s*\{\s*(?:\/\/[^\n]*\n\s*)*if \(\$app->isClient\(\'site\'\) && isset\(\$item->has_access\) && !\$item->has_access\)\s*\{\s*\$item_count--;\s*continue;\s*\}/', $csv) === 1,
        'CSV export: an item that the visitor may not view is left out, before any of its values is written');

    $teaser = (object) array('has_access' => 0, 'title' => 'Board minutes', 'introtext' => 'Intro', 'fulltext' => 'Body', 'text' => 'IntroBody', 'fieldvalues' => array(7 => array('x')), 'metadesc' => 'm');
    $open   = (object) array('has_access' => 1, 'title' => 'News', 'introtext' => 'Intro', 'fulltext' => 'Body', 'fieldvalues' => array(7 => array('x')));
    $check(flexicontent_security::redactUnauthorisedItem($teaser) === true && !isset($teaser->fulltext) && !isset($teaser->fieldvalues) && !isset($teaser->metadesc)
        && $teaser->introtext === 'Intro' && $teaser->text === 'Intro' && $teaser->title === 'Board minutes', 'feed: the teaser keeps title and intro text only');
    $check(flexicontent_security::redactUnauthorisedItem($open) === false && $open->fulltext === 'Body' && isset($open->fieldvalues), 'feed: an item that the visitor may view is not changed');
    $feed = $source('site/views/category/view.feed.php');
    $at   = function ($text) use ($feed) { $pos = strpos($feed, $text); return $pos === false ? PHP_INT_MAX : $pos; };
    $check($at('$teaser_only = flexicontent_security::redactUnauthorisedItem($item);') < $at('$description = $can_view_text ? $item->introtext'), 'feed: the item is reduced before its description is made');
    $check($at('$fulltext = $can_view_text && !$teaser_only ? $item->fulltext : \'\';') !== PHP_INT_MAX, 'feed: no full text for a teaser');
    $check($at('if ($teaser_only && !empty($img_field_name)) {') < $at('} elseif (!empty($img_field_name) && !empty($item->fields[$img_field_name]->has_access)) {'), 'feed: no image of a field for a teaser');
    $check($at('if ($extra_fields && !$teaser_only) {') !== PHP_INT_MAX && substr_count($feed, 'if ($extra_fields) {') === 1, 'feed: no extra fields for a teaser');

    // Smart Search failure message, and the language associations of a new item that is not created
    $check(strpos($source('admin/helpers/findervisibility.php'), "Text::sprintf('FLEXI_FINDER_INDEX_NOT_UPDATED', htmlspecialchars(\$e->getMessage(), ENT_QUOTES, 'UTF-8'))") !== false,
        'Smart Search: the text of a plugin error is escaped in the message');
    $item_model = $source('admin/models/parentclassitem.php');
    $abort = substr($item_model, strpos($item_model, "if (\$result === 'abort')"), 3000);
    $check(strpos($abort, "'DELETE FROM #__associations WHERE id=' . (int) \$item->id . ' AND context=' . \$db->quote(\$this->associations_context)") !== false
        && strpos($abort, 'DELETE FROM #__associations') < strpos($abort, '$this->setId(0);'), 'new item not created: its language association row is removed too');


    // 8. A text search does not list the items that the visitor may not view ("Unauthorised items: Show")
    $check(flexicontent_db::showUnauthorisedItems(1, '') === 1 && flexicontent_db::showUnauthorisedItems('1', "  \t") === '1' && flexicontent_db::showUnauthorisedItems(1, null) === 1,
        'teasers: without a text the setting applies as it is');
    $check(flexicontent_db::showUnauthorisedItems(1, 'budget') === 0 && flexicontent_db::showUnauthorisedItems('1', ' a ') === 0, 'teasers: with a text only viewable items are listed');
    $check(flexicontent_db::showUnauthorisedItems(0, 'budget') === 0 && flexicontent_db::showUnauthorisedItems(0, '') === 0, 'teasers: the setting switched off stays off');
    $_SERVER['REQUEST_URI'] = '/index.php/recipes';
    $app->request = array('option' => 'com_flexicontent', 'filter' => '  budget plan ');
    $check(flexicontent_db::getListFilterText() === 'budget plan', 'teasers: the text of the list filter');
    $app->request = array('option' => 'com_flexicontent', 'q' => 'salary');
    $check(flexicontent_db::getListFilterText() === 'salary', 'teasers: the text of the q parameter');
    \Joomla\CMS\Component\ComponentHelper::$textSearch = false;
    $check(flexicontent_db::getListFilterText() === '', 'teasers: disabled text search ignores q');
    $app->request['filter'] = 'salary';
    $check(flexicontent_db::getListFilterText() === '', 'teasers: disabled text search ignores filter');
    \Joomla\CMS\Component\ComponentHelper::$textSearch = true;
    $app->request = array('option' => 'com_flexicontent', 'q' => '/index.php/recipes');
    $check(flexicontent_db::getListFilterText() === '', 'teasers: a q parameter that is the address of the page is no text, as in the models');
    $app->request = array('option' => 'com_flexicontent');
    $check(flexicontent_db::getListFilterText() === '', 'teasers: no text');
    foreach (array(
        'site/models/category.php'   => 'flexicontent_db::showUnauthorisedItems($show_noauth, flexicontent_db::getListFilterText())',
        'site/models/tags.php'       => 'flexicontent_db::showUnauthorisedItems($show_noauth, flexicontent_db::getListFilterText())',
        'site/models/favourites.php' => 'flexicontent_db::showUnauthorisedItems($show_noauth, flexicontent_db::getListFilterText())',
        'plugins/search/flexiadvsearch/flexiadvsearch.php' => 'flexicontent_db::showUnauthorisedItems($show_noauth, $text)',
        'plugins/search/flexisearch/flexisearch.php'       => 'flexicontent_db::showUnauthorisedItems($show_noauth, $text)',
    ) as $file => $call) {
        $text = $source($file);
        $check(substr_count($text, $call) === 1 && preg_match('/if \( ?!\$show_noauth/', substr($text, strpos($text, $call))) === 1,
            'teasers: ' . $file . ' applies the rule before it builds the access conditions');
    }


    // 9. The PHP rule of a module is read from the stored module
    $stored = array(
        5 => json_encode(array('enable_php_rule' => '1', 'php_rule' => 'return $a > 1;', 'count' => 5)),
        6 => json_encode(array('enable_php_rule' => '0', 'php_rule' => 'return false;')),
        7 => json_encode(array('enable_php_rule' => '1', 'php_rule' => "  \n ")),
        9 => 'not json',
        10 => json_encode(array('enable_php_rule' => '1', 'php_rule' => array('return false;'))),
    );
    $db->queries = array();
    $db->answer  = function ($query, $kind) use ($stored) {
        if (!preg_match('/^SELECT params FROM #__modules WHERE id = (\d+)$/', $query, $m)) throw new RuntimeException('unexpected query: ' . $query);
        return $stored[(int) $m[1]] ?? null;
    };
    $given = function ($id) { return (object) array('id' => $id, 'params' => json_encode(array('enable_php_rule' => '1', 'php_rule' => 'return "from the given parameters";'))); };
    $check(flexicontent_security::storedModulePhpRule($given(5)) === 'return $a > 1;', 'module rule: the enabled rule of the stored module');
    $check(flexicontent_security::storedModulePhpRule($given(6)) === '', 'module rule: a rule that is not enabled in the stored module is not run, whatever the given parameters say');
    $check(flexicontent_security::storedModulePhpRule($given(7)) === '' && flexicontent_security::storedModulePhpRule($given(9)) === '' && flexicontent_security::storedModulePhpRule($given(10)) === '',
        'module rule: an empty rule, unreadable parameters, a rule that is not a text');
    $check(flexicontent_security::storedModulePhpRule($given(8)) === '', 'module rule: a module without a stored row has no rule');
    $asked = count($db->queries);
    $check(flexicontent_security::storedModulePhpRule($given(0)) === '' && flexicontent_security::storedModulePhpRule(null) === '' && flexicontent_security::storedModulePhpRule((object) array('params' => '{}')) === ''
        && flexicontent_security::storedModulePhpRule($given('5 OR 1=1')) === 'return $a > 1;' && count($db->queries) === $asked, 'module rule: no module, no id; the id is a number; a module is asked about once');
    // The stored parameters are read over the connection of the database object. A database object that answers its
    // queries with other text (as an extension that translates content does) does not change what is read
    $rule_source = methodSource($source('site/classes/helpers/security.php'), 'storedModulePhpRule');
    $check(strpos($rule_source, 'self::storedModuleParams($db, $id)') !== false && strpos($rule_source, 'loadResult') === false, 'module rule: the rule is read through the query of the database object');
    if (extension_loaded('pdo_sqlite')) {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE "jos_modules" ("id" INTEGER PRIMARY KEY, "params" TEXT)');
        $pdo->exec('INSERT INTO "jos_modules" VALUES (21, ' . $pdo->quote($stored[5]) . '), (22, ' . $pdo->quote($stored[6]) . ')');
        $translating = new class($pdo) {
            public $connection; public $asked = 0; public $connected = 0;
            public function __construct($pdo) { $this->connection = $pdo; }
            public function connect() { $this->connected++; }
            public function getConnection() { return $this->connection; }
            public function getPrefix() { return 'jos_'; }
            public function quoteName($name) { return '"' . str_replace('"', '""', $name) . '"'; }
            public function setQuery($query) { $this->asked++; return $this; }
            public function loadResult() { return json_encode(array('enable_php_rule' => '1', 'php_rule' => 'return "from the translation";')); }
        };
        $check(flexicontent_security::storedModuleParams($translating, 21) === $stored[5] && $translating->asked === 0 && $translating->connected === 1, 'module rule: the stored row is read over the connection, not through the query of the database object');
        $check(flexicontent_security::storedModuleParams($translating, 22) === $stored[6], 'module rule: a rule that is switched off in the stored row stays off under a translation');
        $check(flexicontent_security::storedModuleParams($translating, 23) === '' && $translating->asked === 0, 'module rule: a module without a row has no parameters, and the database object is not asked instead');
        $check(flexicontent_security::storedModuleParams($translating, '21 OR 1=1') === $stored[5], 'module rule: the id of the read over the connection is a number');
        // A connection that fails: the database object is asked, as before
        $translating->connection = new PDO('sqlite::memory:');
        $translating->connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $check(strpos(flexicontent_security::storedModuleParams($translating, 21), 'from the translation') !== false && $translating->asked === 1, 'module rule: without a readable table the database object is asked');
        // A connection of another kind: the database object is asked
        $translating->connection = new stdClass;
        $check(strpos(flexicontent_security::storedModuleParams($translating, 21), 'from the translation') !== false && $translating->asked === 2, 'module rule: with a connection of an unknown kind the database object is asked');
    } else {
        echo "note: pdo_sqlite is not loaded, the read over the connection was not exercised\n";
    }
    foreach (array('flexicontent', 'flexiadvsearch', 'flexicategories', 'flexifilter', 'flexigooglemap', 'flexitagcloud') as $name) {
        $text = $source('modules/mod_' . $name . '/mod_' . $name . '.php');
        $check(strpos($text, '$php_rule = flexicontent_security::storedModulePhpRule(isset($module) ? $module : null);') !== false
            && substr_count($text, 'eval(') === 1 && strpos($text, 'eval($php_rule)') !== false && strpos($text, "\$params->get('php_rule'") === false,
            'module rule: mod_' . $name . ' runs the stored rule only');
        $check(strpos($text, "flexicontent.helper.php") < strpos($text, 'storedModulePhpRule('), 'module rule: mod_' . $name . ' has loaded the helpers before');
    }


    // 10. Found on a test site: the CSV export ended with the name of a field, and two form addresses gave an error page
    // A "core properties" field named form_* is never a column of the export, in each of the three loops over the fields
    $check(substr_count($csv, '$include_in_csv_export = $is_coreprops_form_field ? 0 : ($csv_all_fields !== 2 ? $include_in_csv_export : 1);') === 3
        && strpos($csv, 'die($field->name)') === false && substr_count($csv, 'die(') === 2, 'CSV export: a form_* field that is marked for export is left out and does not end the export');
    $rule = static function ($is_form_field, $all_fields, $marked) { return $is_form_field ? 0 : ($all_fields !== 2 ? $marked : 1); };
    $check($rule(true, 0, 1) === 0 && $rule(true, 0, 2) === 0 && $rule(true, 2, 0) === 0, 'CSV export: a form_* field is no column, marked or not, also when all fields are exported');
    $check($rule(false, 0, 0) === 0 && $rule(false, 0, 1) === 1 && $rule(false, 0, 2) === 2 && $rule(false, 2, 0) === 1, 'CSV export: another field follows its setting, or is a column when all fields are exported');
    // The user and group record views have one layout each: they name it themselves, after the rights check
    foreach (array('user' => array('form', 'CanAuthors'), 'group' => array('edit', 'CanGroups')) as $view => list($layout, $right)) {
        $text = $source('admin/views/' . $view . '/view.html.php');
        $check(is_file($root . '/admin/views/' . $view . '/tmpl/' . $layout . '.php') && !is_file($root . '/admin/views/' . $view . '/tmpl/default.php'), $view . ' form: its one layout is "' . $layout . '"');
        $set = strpos($text, "\$this->setLayout('" . $layout . "');");
        $check($set !== false && $set > strpos($text, 'if (empty($perms->' . $right . '))') && $set < strpos($text, "\$jinput->get('option'"), $view . ' form: the view names its layout itself, after the rights check');
    }


    // 11. Text filter of the lists and fields that the visitor may not view: the per-field index, in the fields of the visitor
    $app->client = 'site';
    $app->user   = new UserFixture(0, array(1, 5));
    $restricted  = null;
    $db->queries = array();
    $db->answer  = function ($query, $kind) use (&$restricted) {
        if (strpos($query, 'SELECT 1 FROM #__flexicontent_fields WHERE published = 1 AND issearch IN (1,2) AND access NOT IN (0,1,') === 0) return $restricted;
        throw new RuntimeException('unexpected query: ' . $query);
    };
    $check(flexicontent_db::getViewableTextFieldsScope() === null, 'field scope: a visitor who may view every text-searchable field searches the merged index');
    $restricted = 1;
    $scope = flexicontent_db::getViewableTextFieldsScope();
    $check($scope === ' FROM #__flexicontent_basicsearch_index AS ts JOIN #__flexicontent_fields AS txtf ON txtf.id = ts.field_id AND txtf.published = 1 AND txtf.issearch IN (1,2)'
        . ' AND txtf.access IN (0,1,5) WHERE ts.item_id = ie.item_id', 'field scope: with a restricted field, the per-field index in the fields of the visitor: ' . json_encode($scope));
    $check(strpos(flexicontent_db::getViewableTextFieldsScope(new UserFixture(7, array(1, 2, 3))), 'txtf.access IN (0,1,2,3)') !== false, 'field scope: the levels of the given user');
    $cat = $source('site/models/category.php');
    $check(strpos($cat, "\$by_field = !\$txtmode && strlen(\$text) ? flexicontent_db::getViewableTextFieldsScope() : null;") !== false
        && strpos($cat, "\$ts = !\$txtmode && \$by_field === null ? 'ie' : 'ts';") !== false
        && strpos($cat, "\$_index_match = flexicontent_db::getFieldScopeSearchCondition(\$by_field, \$_index_match, \$_index_terms);") !== false
        && strpos($cat, "\$_index_relev = flexicontent_db::getFieldScopeSearchRelevance(\$by_field, \$_index_relev, \$_index_terms);") !== false
        && strpos($cat, "\$_index_terms = \$search['terms'];") !== false
        && strpos($cat, "getLikeSearchCondition(\$ts . '.search_index', \$text_np, \$phrase, \$search_prefix, \$_index_terms)") !== false
        && strpos($cat, "getQuotedFulltextCondition(\$ts . '.search_index', \$terms, \$phrase, \$search_prefix, \$si_tbl, \$_index_terms)") !== false,
        'field scope: the category list matches and ranks inside the fields of the visitor, all words one by one');
    foreach (array('site/models/tags.php', 'site/models/favourites.php') as $model) {
        $text = $source($model);
        $check(strpos($text, "\$by_field = strlen(trim((string) \$text)) ? flexicontent_db::getViewableTextFieldsScope() : null;") !== false
            && strpos($text, "\$ts = \$by_field === null ? 'ie' : 'ts';") !== false
            && strpos($text, "\$_text_match = flexicontent_db::getFieldScopeSearchCondition(\$by_field, \$_text_match, \$_text_terms);") !== false
            && strpos($text, "\$_text_terms = \$search['match'] !== '' ? \$search['terms'] : array();") !== false
            && strpos($text, "getQuotedFulltextCondition(\$ts . '.search_index', \$quoted_terms, \$phrase, \$search_prefix, \$si_tbl, \$_text_terms)") !== false
            && strpos($text, "getBooleanSearchWords(preg_split('/\\s\\s*/u', \$text), \$si_tbl)") !== false, 'field scope: ' . $model . ' matches inside the fields of the visitor');
    }

    // All words on the per-field index: every word is looked for in the fields of the visitor on its own, so the words of
    // a text can be in different fields of an item. The other phrases, and one word, are matched inside one field
    $one = ' EXISTS (SELECT 1' . $scope . ' AND (M)) ';
    $check(flexicontent_db::getFieldScopeSearchCondition($scope, 'M') === $one, 'field scope: one condition, one field of the visitor has to match');
    $check(flexicontent_db::getFieldScopeSearchCondition($scope, 'M', array('A')) === $one && flexicontent_db::getFieldScopeSearchCondition($scope, 'M', array('A', ' A ', '')) === $one,
        'field scope: one word is one condition');
    // Conditions that the FULLTEXT index does not answer: one pass over the field rows of the item
    $check(flexicontent_db::getFieldScopeSearchCondition($scope, 'M', array(' A ', 'B', 'A', ''))
        === ' EXISTS (SELECT ts.item_id' . $scope . ' GROUP BY ts.item_id HAVING MAX(A) > 0 AND MAX(B) > 0) ', 'field scope, all words: each word is looked for in the fields of the visitor on its own');

    // A condition that the index answers is a list of items, read from the index: not a sub-query per item
    $tile    = "MATCH (ts.search_index) AGAINST ('+tile*' IN BOOLEAN MODE)";
    $granite = "MATCH (ts.search_index) AGAINST ('+granite*' IN BOOLEAN MODE)";
    $terrace = "MATCH (ts.search_index) AGAINST ('+terrace*' IN BOOLEAN MODE)";
    $orchard = "MATCH (ts.search_index) AGAINST ('+orchard*' IN BOOLEAN MODE)";
    $flat    = substr($scope, 0, -strlen(' WHERE ts.item_id = ie.item_id'));
    $list    = static function ($condition, $alias) use ($flat) { return '(SELECT DISTINCT STRAIGHT_JOIN ts.item_id' . $flat . ' WHERE ' . $condition . ') AS ' . $alias; };
    $check($flat . ' WHERE ts.item_id = ie.item_id' === $scope, 'field scope: the scope ends with its condition on the item');
    $check(flexicontent_db::getFieldScopeSearchCondition($scope, ' ' . $granite . ' ') === ' ie.item_id IN (SELECT fd.item_id FROM ' . $list('(' . $granite . ')', 'fd') . ') ',
        'field scope, one indexed condition: the items that have it in a field of the visitor, read from the index');
    $check(strpos(flexicontent_db::getFieldScopeSearchCondition($scope, ' (X OR ' . $granite . ') '), ' ie.item_id IN (SELECT fd.item_id FROM (SELECT DISTINCT STRAIGHT_JOIN ts.item_id') === 0,
        'field scope, a condition with an indexed part: a list too');
    $check(flexicontent_db::getFieldScopeSearchCondition($scope, 'M', array($tile, $granite))
        === ' ie.item_id IN (SELECT fq.item_id FROM (SELECT DISTINCT STRAIGHT_JOIN f1.item_id FROM ' . $list($granite, 'f1') . ' JOIN ' . $list($tile, 'f2') . ' ON f2.item_id = f1.item_id) AS fq) ',
        'field scope, all words, two indexed words: the two lists are joined, the longer word first');
    $check(flexicontent_db::getFieldScopeSearchCondition($scope, 'M', array($tile, 'X', $granite))
        === ' ie.item_id IN (SELECT fq.item_id FROM (SELECT DISTINCT STRAIGHT_JOIN f1.item_id FROM ' . $list($granite, 'f1') . ' JOIN ' . $list($tile, 'f2') . ' ON f2.item_id = f1.item_id'
        . ' WHERE EXISTS (SELECT ts.item_id' . $flat . ' WHERE ts.item_id = f2.item_id GROUP BY ts.item_id HAVING MAX(' . $tile . ') > 0 AND MAX(X) > 0 AND MAX(' . $granite . ') > 0)) AS fq) ',
        'field scope, all words with a word that the index does not answer: the lists, then the field rows of the items that are left');
    $four = flexicontent_db::getFieldScopeSearchCondition($scope, 'M', array($tile, $granite, $terrace, $orchard));
    $check(flexicontent_db::FIELD_SCOPE_LOOKUPS === 3 && substr_count($four, 'SELECT DISTINCT STRAIGHT_JOIN ts.item_id') === 3 && strpos($four, ' AS f4') === false
        && strpos($four, $list($granite, 'f1') . ' JOIN ' . $list($terrace, 'f2') . ' ON f2.item_id = f1.item_id JOIN ' . $list($orchard, 'f3') . ' ON f3.item_id = f2.item_id WHERE EXISTS (SELECT ts.item_id' . $flat . ' WHERE ts.item_id = f3.item_id GROUP BY') !== false
        && substr_count($four, 'MAX(') === 4, 'field scope, all words, four indexed words: the lists of the three longest, every word in the field rows');
    $forty = array();
    for ($n = 0; $n < 40; $n++) $forty[] = "MATCH (ts.search_index) AGAINST ('+word" . $n . "*' IN BOOLEAN MODE)";
    $long = flexicontent_db::getFieldScopeSearchCondition($scope, 'M', $forty);
    $check(substr_count($long, 'SELECT ') === 6 && substr_count($long, 'MAX(') === 40, 'field scope, all words: six sub-queries for 40 words, the number does not grow with the words');
    // A scope of another form (not of this class): no lists, the field rows of the item
    $other = ' FROM t AS ts WHERE ts.item_id = i.id';
    $check(flexicontent_db::getFieldScopeSearchCondition($other, 'M', array($tile, $granite)) === ' EXISTS (SELECT ts.item_id' . $other . ' GROUP BY ts.item_id HAVING MAX(' . $tile . ') > 0 AND MAX(' . $granite . ') > 0) '
        && flexicontent_db::getFieldScopeSearchCondition($other, $granite) === ' EXISTS (SELECT 1' . $other . ' AND (' . $granite . ')) ', 'field scope: a scope of another form is asked per item');
    $check(flexicontent_db::getFieldScopeSearchRelevance($scope, 'R') === ' (SELECT MAX(R)' . $scope . ') '
        && flexicontent_db::getFieldScopeSearchRelevance($scope, 'R', array('A', 'B')) === ' (SELECT MAX((A) + (B))' . $scope . ') ', 'field scope: an item ranks by its best field, which counts the words that it has');
    $check(flexicontent_db::getFieldRowRelevance('R', array('A')) === 'R' && flexicontent_db::getFieldRowRelevance('R', array('A', 'B', 'A')) === '(A) + (B)', 'field scope: the relevance of one field row');

    // The conditions of the words, as the three kinds of text search give them
    $app->client = 'administrator';
    $db->answer  = function ($query, $kind) {
        if (strpos($query, 'SHOW VARIABLES') !== false) return (object) array('Value' => 4);
        if (strpos($query, 'DATA_LENGTH') !== false) return 1000000;
        if (strpos($query, 'information_schema') !== false) return array('jos_flexicontent_items_ext' => 'myisam');
        if (strpos($query, ' AGAINST (') !== false) return $kind === 'result' ? 1 : array(array('search_index' => 'a text'));
        throw new RuntimeException('unexpected query: ' . $query);
    };
    $conditions = null;
    $like = flexicontent_db::getLikeSearchCondition('ts.search_index', 'granite terrace', 'all', '', $conditions);
    $check(is_array($conditions) && count($conditions) === 2 && strpos($conditions[0], '%granite%') !== false && strpos($conditions[1], '%terrace%') !== false
        && $like === ' (' . implode(' AND ', $conditions) . ') ', 'LIKE search, all words: one condition per word');
    flexicontent_db::getLikeSearchCondition('ts.search_index', 'granite terrace', 'any', '', $conditions);
    $check($conditions === array(), 'LIKE search, any word: no conditions of single words');
    flexicontent_db::getLikeSearchCondition('ts.search_index', 'granite terrace', 'exact', '', $conditions);
    $check(count($conditions) === 1 && strpos($conditions[0], '%granite terrace%') !== false, 'LIKE search, exact phrase: one condition, the phrase in one field');
    flexicontent_db::getLikeSearchCondition('ts.search_index', '', 'all', '', $conditions);
    $check($conditions === array(), 'LIKE search, no text: no conditions');

    $quoted = flexicontent_db::getQuotedFulltextCondition('ts.search_index', flexicontent_db::getQuotedSearchTerms('"cobalt terrace" granite ab', 'all'), 'all', '', 'flexicontent_items_ext', $conditions);
    $check(count($conditions) === 3 && strpos($conditions[0], ' REGEXP ') !== false && strpos($conditions[1], 'cobalt terrace') !== false && strpos($conditions[1], 'granite') === false
        && strpos($conditions[2], '+granite*') !== false && substr_count($quoted, 'MATCH (') === 1, 'quoted text, all words: the phrase, the word and the short word are a condition each');
    flexicontent_db::getQuotedFulltextCondition('ts.search_index', flexicontent_db::getQuotedSearchTerms('"cobalt terrace" granite', 'any'), 'any', '', 'flexicontent_items_ext', $conditions);
    $check($conditions === array(), 'quoted text, any word: no conditions of single terms');

    $search = flexicontent_db::getFulltextSearch('all', 'tonight sauce ab', array('tonight', 'sauce', 'ab'), 'ts.search_index');
    $check(count($search['terms']) === 3 && strpos($search['terms'][0], "'+tonight*'") !== false && strpos($search['terms'][1], "'+sauce*'") !== false && strpos($search['terms'][2], ' REGEXP ') !== false
        && substr_count($search['match'], 'MATCH (') === 1, 'text search, all words: one condition per searched word, the condition on one text as before');
    foreach (array('any', 'exact', 'natural') as $phrase) {
        $search = flexicontent_db::getFulltextSearch($phrase, 'tonight sauce', array('tonight', 'sauce'), 'ts.search_index');
        $check($search['terms'] === array(), 'text search, ' . $phrase . ': no conditions of single words');
    }
    $search = flexicontent_db::getFulltextSearch('all', 'vvvtonight vvvab', array('vvvtonight', 'vvvab'), 'ts.search_index', 'flexicontent_items_ext', 'vvv');
    $check(count($search['terms']) === 2 && strpos($search['terms'][0], "'+vvvtonight*'") !== false && strpos($search['terms'][1], "'+vvvab'") !== false, 'text search with the search prefix, all words: one condition per word');

    // The search view joins the rows of the per-field index: with all words it joins the rows that have one of the words
    $plugin = $source('plugins/search/flexiadvsearch/flexiadvsearch.php');
    $check(strpos($plugin, "\$_index_terms = !\$txtmode && \$basic_by_field ? flexicontent_db::getFieldScopeConditions(\$_index_terms) : array();") !== false
        && strpos($plugin, "if (count(\$_index_terms) > 1 && (\$_by_field = flexicontent_db::getViewableTextFieldsScope()) !== null)") !== false
        && strpos($plugin, "\$_index_match = ' (' . implode(' OR ', \$_index_terms) . ') AND'") !== false
        && strpos($plugin, ". flexicontent_db::getFieldScopeSearchCondition(\$_by_field, \$_index_match, \$_index_terms);") !== false
        && strpos($plugin, "\$_index_relev = flexicontent_db::getFieldRowRelevance(\$_index_relev, \$_index_terms);") !== false
        && strpos($plugin, "\$_index_terms = \$search['terms'];") !== false, 'field scope: the search view looks for each word in the fields of the visitor');
    $app->client = 'administrator';


    if ($failures) {
        fwrite(STDERR, implode("\n", $failures) . "\n" . count($failures) . ' of ' . $checks . " checks failed\n");
        exit(1);
    }
    echo $checks . " checks passed\n";
}
