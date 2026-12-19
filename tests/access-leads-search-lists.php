<?php
/**
 * Access level of the Smart Search links, field access in the basic-index search, category path in the item lists.
 * Runs the real methods with stubs and dummy values; no Joomla bootstrap, no database (the SQL is built, not executed).
 */
namespace Joomla\String {
    final class StringHelper { public static function stristr($text, $term) { return stristr($text, $term); } }
}
namespace Joomla\Database {
    interface DatabaseInterface {}
}
namespace Joomla\Utilities {
    final class ArrayHelper { public static function toInteger($a) { return array_map('intval', (array) $a); } }
}
namespace Joomla\Registry {
    class Registry {
        public function __construct($data = null) {}
        public function get($key, $default = null) { return $default; }
        public function merge($other) { return $this; }
    }
}
namespace Joomla\CMS {
    final class Factory {
        public static $app; public static $db;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($name) { return \Joomla\CMS\Factory::$db; } }; }
    }
}
namespace Joomla\CMS\Access {
    final class Access { public static $levels = array(1, 5); public static function getAuthorisedViewLevels($uid) { return self::$levels; } }
}
namespace Joomla\CMS\Component {
    final class ComponentHelper {
        public static function isEnabled($option) { return true; }
        public static function getParams($option, $strict = false) { return new \Joomla\Registry\Registry; }
    }
}
namespace Joomla\CMS\Language {
    final class Text { public static function _($s) { return $s; } }
}
namespace Joomla\CMS\Plugin {
    final class PluginHelper { public static function getPlugin($folder, $name) { return (object) array('params' => '{}'); } }
}
namespace Joomla\CMS\Router {
    final class Route { public static function _($url) { return $url; } }
}
namespace Joomla\Plugin\Finder\Flexicontent\Extension {
    class Result extends \stdClass {
        public $access;
        public function setLanguage() {}
        public function addInstruction($group, $property) {}
        public function addTaxonomy($branch, $title, $state = 1, $access = 1, $language = '*') {}
    }
    final class Helper {
        public static function prepareContent($text, $params = null, $item = null) { return $text; }
        public static function getContentExtras($item) {}
    }
    final class Indexer { const META_CONTEXT = 3; }
}
namespace {
    error_reporting(E_ALL);
    set_error_handler(static function ($severity, $message, $file, $line) {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });

    define('_JEXEC', 1);
    require_once __DIR__ . '/../site/classes/helpers/security.php';
    require_once __DIR__ . '/../admin/helpers/findervisibility.php';
    define('JVERSION', '6.0.0');
    define('JPATH_ROOT', dirname(__DIR__));
    define('FLEXI_J16GE', true);
    define('FLEXI_J40GE', true);
    define('FLEXI_FISH', false);
    $_SERVER['REQUEST_URI'] = '/';

    function methodSource($source, $name) {
        $start = strpos($source, 'function ' . $name . '(');
        if ($start === false) throw new \RuntimeException('Method ' . $name . ' is missing');
        $method = ''; $depth = 0; $opened = false;
        foreach (token_get_all('<?php ' . substr($source, $start)) as $token) {
            if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
            $method .= is_array($token) ? $token[1] : $token;
            if ($token === '{') { ++$depth; $opened = true; }
            if ($token === '}' && --$depth === 0 && $opened) break;
        }
        return $method;
    }

    $failures = array(); $checks = 0;
    $check = static function ($ok, $label) use (&$failures, &$checks) { ++$checks; if (!$ok) $failures[] = $label; };


    /**
     * Stubs shared by the three parts
     */

    final class ParamsFixture {
        public $v;
        public function __construct(array $v = array()) { $this->v = $v; }
        public function get($k, $d = null) { return array_key_exists($k, $this->v) ? $this->v[$k] : $d; }
        public function set($k, $val) { $this->v[$k] = $val; }
    }
    final class InputFixture {
        public $v = array();
        public function get($k, $d = null, $filter = null) { return array_key_exists($k, $this->v) ? $this->v[$k] : $d; }
        public function getCmd($k, $d = null) { return $this->get($k, $d); }
        public function getInt($k, $d = null) { return $this->get($k, $d); }
        public function getString($k, $d = null) { return $this->get($k, $d); }
        public function getWord($k, $d = null) { return $this->get($k, $d); }
        public function set($k, $val) { $this->v[$k] = $val; }
    }
    final class UserFixture {
        public $id = 0; public $guest = 1; public $levels = array(1, 5); public $can = false;
        public function get($k, $d = null) { return $k === 'id' ? $this->id : $d; }
        public function authorise($action, $asset = null) { return $this->can; }
        public function getAuthorisedViewLevels() { return $this->levels; }
    }
    final class AppFixture {
        public $input; public $user; public $state = array(); public $params;
        public function __construct() { $this->input = new InputFixture; $this->user = new UserFixture; $this->params = new ParamsFixture; }
        public function getParams($option = null) { return $this->params; }
        public function getIdentity() { return $this->user; }
        private $requestSettings = [];
        public function set($k, $v) { $this->requestSettings[$k] = $v; }
        public function get($k, $d = null) { return $this->requestSettings[$k] ?? $d; }
        public function setUserState($k, $v) { $this->state[$k] = $v; }
        public function getUserState($k, $d = null) { return array_key_exists($k, $this->state) ? $this->state[$k] : $d; }
        public function isClient($client) { return $client === 'site'; }
        public function getLanguageFilter() { return false; }
        public function getLanguage() { return new class { public function getTag() { return 'en-GB'; } }; }
    }
    final class QueryFixture {
        public $select = array(); public $from = ''; public $join = array(); public $where = array();
        public $update = '', $assignments = [];
        public function update($s) { $this->update = $s; return $this; }
        public function set($s) { $this->assignments[] = $s; return $this; }
        public function select($s) { $this->select[] = $s; return $this; }
        public function from($s) { $this->from = $s; return $this; }
        public function join($type, $s) { $this->join[] = $type . ' JOIN ' . $s; return $this; }
        public function where($s) { $this->where[] = $s; return $this; }
        public function clear() { return $this; }
        public function group($s) { return $this; }
        public function order($s) { return $this; }
        public function __toString() {
            if ($this->update) return 'UPDATE ' . $this->update . ' SET ' . implode(', ', $this->assignments) . ' WHERE ' . implode(' AND ', $this->where);
            return 'SELECT ' . implode(', ', $this->select) . ' FROM ' . $this->from . ' ' . implode(' ', $this->join)
                . ($this->where ? ' WHERE ' . implode(' AND ', $this->where) : '');
        }
    }
    // Records every statement, the answers come from the callback of each part
    final class DbFixture implements \Joomla\Database\DatabaseInterface {
        public $queries = array(); public $current = ''; public $answer;
        /**
         * The article categories, which flexicontent_security::viewableCategoryIdList() reads once (not recorded in $queries).
         * 3 holds 4 (both viewable), 6 (unpublished) which holds 7, and 8 (a view level that the user lacks):
         * published and viewable path = 3,4 / published path = 3,4,8
         */
        const CATEGORIES_SQL = "SELECT c.id, c.lft, c.rgt, c.published, c.access FROM #__categories AS c WHERE c.extension = 'com_content'";
        public static $categories = array(array(3, 1, 10, 1, 1), array(4, 2, 3, 1, 1), array(6, 4, 7, 0, 1), array(7, 5, 6, 1, 1), array(8, 8, 9, 1, 9));
        public function getQuery($new = false) { return new QueryFixture; }
        public function setQuery($query, $offset = 0, $limit = 0) { $this->current = (string) $query; if ($this->current !== self::CATEGORIES_SQL) $this->queries[] = $this->current; return $this; }
        public function execute() { return true; }
        public function loadResult() { return ($this->answer)('result', $this->current); }
        public function loadObject() { return ($this->answer)('object', $this->current); }
        public function loadColumn($offset = 0) { return ($this->answer)('column', $this->current); }
        public function loadObjectList($key = '') {
            if ($this->current === self::CATEGORIES_SQL) return array_map(static function ($c) { return (object) array_combine(array('id', 'lft', 'rgt', 'published', 'access'), $c); }, self::$categories);
            return ($this->answer)('list', $this->current);
        }
        public function getNullDate() { return '0000-00-00 00:00:00'; }
        public function quoteName($s) { return $s; }
        public function quote($text, $escape = true) { return "'" . ($escape ? addslashes($text) : $text) . "'"; }
        public function escape($text, $extra = false) { return addslashes($text); }
    }

    final class flexicontent_db {
        public static $tables = array(); public static $direct = array(); public static $searches = array();
        public static function getQuotedSearchTerms($text, $phrase) { return null; }
        public static function limitSearchText($text) { return (string) $text; }
        public static function getListFilterText() { return trim((string) (\Joomla\CMS\Factory::$app->input->v['filter'] ?? '')); }
        public static function showUnauthorisedItems($show_noauth, $text) { return trim((string) $text) === '' ? $show_noauth : 0; }
        // Null: the visitor may view every text-searchable field. Otherwise the sub-query on the per-field index
        public static $scope = null;
        public static function getViewableTextFieldsScope($user = null) { return self::$scope; }
        public static function useLikeSearch($like_any, $text) { return false; }
        public static function getFulltextSearch($phrase, $text, $words, $column, $tbl = 'flexicontent_items_ext', $prefix = '', $check_index = true) {
            if ($check_index) self::$tables[] = $tbl;
            self::$searches[] = array($phrase, $text, $words, $column, $tbl, $prefix);
            $match = ' MATCH (' . $column . ") AGAINST ('+" . implode('* +', $words) . "*' IN BOOLEAN MODE) ";
            return array('match' => $match, 'relev' => $match, 'hits' => array(), 'stopwords' => array(), 'prefixwords' => array(), 'skippedwords' => array(), 'terms' => array());
        }
        public static function getFieldScopeSearchCondition($scope, $match, $conditions = array()) { return ' EXISTS (SELECT 1' . $scope . ' AND (' . $match . ')) '; }
        public static function getFieldScopeSearchRelevance($scope, $relev, $conditions = array()) { return ' (SELECT MAX(' . $relev . ')' . $scope . ') '; }
        public static function getFieldRowRelevance($relev, $conditions = array()) { return $relev; }
        public static function getFieldScopeConditions($conditions) { return array_values((array) $conditions); }
        public static function getTitleRelevance($phrase, $text_np, $words_np) { return " MATCH (i.title) AGAINST ('" . implode('* ', $words_np) . "*' IN BOOLEAN MODE) "; }
        public static function getBooleanSearchWords($words, $tbl = 'flexicontent_items_ext', $col = 'search_index', $required = false) {
            return array_values(array_filter($words, 'strlen'));
        }
        public static function removeInvalidWords($words, &$stopwords, &$shortwords, $tbl = 'flexicontent_items_ext', $col = 'search_index', $isprefix = 1) {
            self::$tables[] = $tbl;
            return $words;
        }
        public static function buildItemOrderBy($params, &$order, ...$more) { $order = array(1 => 'title', 2 => ''); return ' ORDER BY i.title ASC'; }
        // This fixture has one available type and no form or module restrictions.
        public static function searchTypes(array $types, array $scope, array $requested) {
            if ($scope || $requested) throw new \RuntimeException('Unexpected type restriction');
            return array($types, array_keys($types), array(), array());
        }
        public static function getTypeData($ids = null, $load_params = true) { return array(7 => (object) array('id' => 7, 'params' => new ParamsFixture)); }
        public static function directQuery($query) { self::$direct[] = $query; return array((object) array('id' => 5, 'fc_list_total' => 1)); }
    }
    final class flexicontent_html { public static function getUserCurrentLang() { return 'en'; } }
    require_once JPATH_ROOT . '/site/classes/helpers/favs.php';
    flexicontent_favs::getInstance()->records = (object) ['item' => [21 => 1]];
    final class FlexicontentHelperRoute { public static function getItemRoute(...$args) { return 'index.php?option=com_flexicontent&view=item'; } }
    final class FlexicontentFields {
        public static $fields = array();
        public static function getSearchFields(...$args) { return self::$fields; }
        public static function getLangHandler($tag, $only = false) { return false; }
        public static function _getCategories($list) { return array(); }
    }

    \Joomla\CMS\Factory::$app = new AppFixture;
    \Joomla\CMS\Factory::$db  = new DbFixture;


    /**
     * 1. Smart Search: the link access carries the levels of the item, of its main category and of its type
     */

    $finder = file_get_contents(JPATH_ROOT . '/plugins/finder/flexicontent/flexicontent.php');
    $finder_methods = '';
    foreach (array('onFinderAfterSave', 'onFinderBeforeSave', 'index', 'getListParameter', 'getUrl', 'translateState',
        'getCategoryVisibility', 'getLinkAccess', 'getStateQuery', 'itemAccessChange', 'categoryAccessChange', 'typeAccessChange') as $name)
    {
        $finder_methods .= ' public ' . methodSource($finder, $name);
    }

    eval('namespace Joomla\Plugin\Finder\Flexicontent\Extension;
        use Joomla\CMS\Factory;
        use Joomla\CMS\Component\ComponentHelper;
        use Joomla\CMS\Event\Finder as FinderEvent;
        use Joomla\Database\DatabaseInterface;
        use Joomla\Registry\Registry;
        final class FinderFixture {
            protected static bool $isJ4GE = false;
            protected $extension = "com_flexicontent";
            protected $layout = "item";
            protected $table = "#__content";
            protected $state_field = "state";
            public $params; public $db; public $indexer; public $calls = array(); public $items = array();
            public $old_access; public $old_cataccess; public $old_typeaccess;
            private $categoryVisibility = array();
            public function __construct($db) {
                $this->db = $db;
                $this->params = new \ParamsFixture;
                $this->indexer = new class { public $indexed = array(); public function index($item) { $this->indexed[] = clone $item; } };
            }
            // The item as the list query of the adapter returns it: the item level only, without the level of the type
            public function item($id) {
                $row = $this->items[$id];
                $item = new Result;
                foreach (array("id" => $id, "title" => "Dummy", "summary" => "dummy intro", "body" => "dummy text", "state" => 1,
                    "catid" => $row->catid, "access" => $row->access, "category" => "Dummy category", "cat_state" => 1,
                    "cat_access" => $row->cat_access, "fc_type_id" => $row->type_id, "params" => "", "metadata" => "",
                    "slug" => $id . ":dummy", "catslug" => $row->catid . ":dummy", "language" => "*", "author" => "",
                    "created_by_alias" => "") as $k => $v) $item->$k = $v;
                return $item;
            }
            protected function reindex($id) { $this->calls[] = array("reindex", (int) $id); $this->index($this->item($id)); }
            protected function change($id, $property, $value) { $this->calls[] = array("change", (int) $id, $property, (int) $value); return true; }
            protected function checkItemAccess($row) {}
            protected function checkCategoryAccess($row) {}
            protected function getItemMenuTitle($url) { return ""; }
            private function removeLegacyLinks($id, bool $removeTaxonomies = true): bool { return false; }
            ' . $finder_methods . '
        }');

    // Dummy records: type 7 is Registered (2), type 8 is Public (1)
    $types = array(
        7 => (object) array('id' => 7, 'name' => 'Dummy members', 'published' => 1, 'access' => 2),
        8 => (object) array('id' => 8, 'name' => 'Dummy public', 'published' => 1, 'access' => 1),
    );
    $finder_items = array(
        101 => (object) array('id' => 101, 'state' => 1, 'access' => 1, 'catid' => 3, 'cat_access' => 1, 'type_id' => 7),
        102 => (object) array('id' => 102, 'state' => 1, 'access' => 3, 'catid' => 3, 'cat_access' => 1, 'type_id' => 7),
        103 => (object) array('id' => 103, 'state' => 1, 'access' => 1, 'catid' => 4, 'cat_access' => 2, 'type_id' => 8),
        104 => (object) array('id' => 104, 'state' => 1, 'access' => 1, 'catid' => 3, 'cat_access' => 1, 'type_id' => 8),
        105 => (object) array('id' => 105, 'state' => 1, 'access' => 1, 'catid' => 3, 'cat_access' => 1, 'type_id' => 99),
    );
    $old_type_access = 1;

    // Answers the state query of the adapter from the dummy records above
    $finder_db = \Joomla\CMS\Factory::$db;
    $finder_db->answer = static function ($kind, $sql) use (&$types, &$finder_items, &$old_type_access) {
        if ($kind === 'column' && str_starts_with($sql, 'SELECT url FROM #__finder_links WHERE url LIKE ')) return [];
        if (strpos($sql, 'MIN(CASE WHEN p.published') !== false) {
            preg_match('/c.id = (\d+)$/', $sql, $match);
            $level = (int) $match[1] === 4 ? 2 : null;
            return (object) array('published' => 1, 'lowest' => $level, 'highest' => $level);
        }
        if (strpos($sql, 'FROM #__flexicontent_types') !== false)
        {
            return $kind === 'result' ? $old_type_access : $types;
        }
        if (!preg_match('/WHERE (a\.id|parent\.id|t\.id) = (\d+)$/', $sql, $m)) throw new \RuntimeException('Unexpected query: ' . $sql);
        $col  = array('a.id' => 'id', 'parent.id' => 'catid', 't.id' => 'type_id')[$m[1]];
        $rows = array();
        foreach ($finder_items as $row)
        {
            if ((int) $row->$col !== (int) $m[2]) continue;
            $row = clone $row;
            $row->type_state = $types[$row->type_id]->published ?? 0;
            $row->type_access = isset($types[$row->type_id]) ? $types[$row->type_id]->access : null;
            $rows[] = $row;
        }
        return $kind === 'object' ? ($rows ? $rows[0] : null) : $rows;
    };

    $fixtureClass = 'Joomla\Plugin\Finder\Flexicontent\Extension\FinderFixture';
    $indexedAccess = static function ($id) use ($fixtureClass, $finder_db, &$finder_items) {
        $f = new $fixtureClass($finder_db);
        $f->items = $finder_items;
        $f->index($f->item($id));
        return count($f->indexer->indexed) === 1 ? $f->indexer->indexed[0]->access : null;
    };

    $check($indexedAccess(101) === 2, 'finder: a public item of a Registered type is indexed as Registered');
    $check($indexedAccess(102) === 0, 'finder: distinct non-public levels require both memberships');
    $check($indexedAccess(103) === 2, 'finder: a public item in a Registered category is indexed as Registered');
    $check($indexedAccess(104) === 1, 'finder: a public item of a public type in a public category stays public');
    $check($indexedAccess(105) === 1, 'finder: an item of an unknown type keeps the level of item and category');

    // Saving the item with a changed access level: the reindex that follows no longer puts back the item level
    $f = new $fixtureClass($finder_db);
    $f->items = $finder_items;
    $f->old_access = 2;
    $f->onFinderAfterSave('com_content.article', (object) array('id' => 101, 'access' => 1), false);
    $check($f->calls === array(array('change', 101, 'access', 2), array('reindex', 101)), 'finder: item save updates and reindexes the link');
    $check(end($f->indexer->indexed)->access === 2, 'finder: the reindex after an item save keeps the level of the type');

    // The category of items 101, 102, 104 and 105 goes from Registered back to Public: the type level must stay
    $f = new $fixtureClass($finder_db);
    $f->old_cataccess = 2;
    $f->onFinderAfterSave('com_categories.category', (object) array('id' => 3, 'access' => 1), false);
    // Check the exact set of URLs and both assignments in the single update.
    $expectedUpdate = static function (array $rows) {
        $urls = [];
        $cases = [];
        foreach ($rows as $id => $values) {
            $urls[] = $url = "'index.php?option=com_flexicontent&view=item&id=" . $id . "'";
            foreach ($values as $column => $value) $cases[$column][] = 'WHEN ' . $url . ' THEN ' . $value;
        }
        $sets = [];
        foreach ($cases as $column => $whens) $sets[] = $column . ' = CASE url ' . implode(' ', $whens) . ' ELSE ' . $column . ' END';
        return 'UPDATE #__finder_links SET ' . implode(', ', $sets) . ' WHERE url IN (' . implode(',', $urls) . ')';
    };
    $check(end($finder_db->queries) === $expectedUpdate([
        101 => ['access'=>2, 'state'=>1], 102 => ['access'=>0, 'state'=>1],
        104 => ['access'=>1, 'state'=>1], 105 => ['access'=>1, 'state'=>0],
    ]), 'finder: a category access change keeps the level of the type');

    // The type 7 goes from Public to Registered
    $f = new $fixtureClass($finder_db);
    $types[7]->access = 2; $old_type_access = 1;
    $f->onFinderBeforeSave('com_flexicontent.type', (object) array('id' => 7, 'access' => 2), false);
    $check((int) $f->old_typeaccess === 1 && strpos(end($finder_db->queries), 'id = 7') !== false, 'finder: the access level of the type is read before save');
    $f->onFinderAfterSave('com_flexicontent.type', (object) array('id' => 7, 'access' => 2), false);
    $check(end($finder_db->queries) === $expectedUpdate([101=>['access'=>2],102=>['access'=>0]]), 'finder: a type access change updates the links of its items only');

    // ... an unchanged level or a new type does nothing
    $f = new $fixtureClass($finder_db);
    $old_type_access = 2;
    $before = count($finder_db->queries);
    $f->onFinderBeforeSave('com_flexicontent.type', (object) array('id' => 7, 'access' => 2), false);
    $f->onFinderAfterSave('com_flexicontent.type', (object) array('id' => 7, 'access' => 2), false);
    $f->onFinderAfterSave('com_flexicontent.type', (object) array('id' => 0, 'access' => 2), true);
    $check($f->calls === array() && count($finder_db->queries) === $before + 1, 'finder: a type saved with the same access level, or a new type, changes no link');


    /**
     * 2. Search plugin, basic index: a user that may not view a text-searchable field gets the per-field index
     */

    $plugin = file_get_contents(JPATH_ROOT . '/plugins/search/flexiadvsearch/flexiadvsearch.php');
    $plugin_methods = 'public ' . methodSource($plugin, 'onContentSearch') . ' public ' . methodSource($plugin, '_buildTextSearch');

    $search_db = new DbFixture;
    $has_hidden_field = null;
    $search_db->answer = static function ($kind, $sql) use (&$has_hidden_field) {
        if ($kind === 'result') return $has_hidden_field;
        if ($kind === 'list') return array((object) array('id' => 5, 'text' => 'dummy text', 'type_id' => 7, 'state' => 1, 'slug' => '5:dummy', 'categoryslug' => '3:dummy', 'language' => '*'));
        return null;
    };

    // The text search clause is a static of the method: one class per search
    $search = static function ($txtmode, $hidden_field) use ($plugin_methods, $search_db, &$has_hidden_field) {
        static $n = 0;
        $class = 'SearchFixture' . (++$n);
        eval('use Joomla\Utilities\ArrayHelper;
            final class ' . $class . ' {
                public $_params; public $_active_search;
                public function onContentSearchAreas() { return array("flexicontent" => "FLEXICONTENT"); }
                ' . $plugin_methods . '
            }');
        \Joomla\CMS\Factory::$db = $search_db;
        \Joomla\CMS\Factory::$app->input->v = array('option' => 'com_flexicontent', 'view' => 'search');
        $search_db->queries = array(); flexicontent_db::$direct = array(); flexicontent_db::$tables = array();
        $has_hidden_field = $hidden_field;
        FlexicontentFields::$fields = array(12 => (object) array('id' => 12, 'access' => 1), 13 => (object) array('id' => 13, 'access' => 2));

        $fixture = new $class;
        $fixture->_params = new ParamsFixture(array('txtmode' => $txtmode));
        $list = $fixture->onContentSearch('alpha beta', 'all');

        return (object) array(
            'list'    => $list,
            'match'   => flexicontent_db::$direct[0],
            'data'    => end($search_db->queries),
            'checks'  => array_values(array_filter($search_db->queries, static function ($q) { return strpos($q, 'FROM #__flexicontent_fields') !== false; })),
            'tables'  => flexicontent_db::$tables,
        );
    };

    // The user of the fixture is a guest with the view levels 1 and 5
    $levels_ok = 'txtf.access IN (0,1,5)';

    $r = $search(0, null);
    $check(strpos($r->match, 'i.catid IN (3,4)') !== false && strpos($r->match, 'ancestor.') === false,
        'search: the main category and its ancestors must be published and accessible (as a list of category ids, not as a sub-query per item)');
    $check(count($r->list) === 1, 'search: the basic index search returns its result');
    $check(count($r->checks) === 1 && strpos($r->checks[0], 'published = 1 AND issearch IN (1,2) AND access NOT IN (0,1,5)') !== false,
        'search: the basic index looks for text-searchable fields that the user may not view');
    $check(strpos($r->match, "JOIN #__flexicontent_items_ext AS ie ON ie.item_id = i.id AND  MATCH (ie.search_index) AGAINST ('+alpha* +beta*' IN BOOLEAN MODE)") !== false
        && strpos($r->match, 'basicsearch_index') === false && strpos($r->match, 'txtf') === false,
        'search: without such a field the merged basic index is matched as before');
    $check(strpos($r->data, ', ie.search_index AS text') !== false && strpos($r->data, ' ts') === false, 'search: without such a field the merged text is shown as before');
    $check($r->tables === array('flexicontent_items_ext'), 'search: without such a field the words are checked in the merged index');

    $r = $search(0, '1');
    $check(count($r->list) === 1, 'search: the per-field basic index search returns its result');
    $check(strpos($r->match, "JOIN #__flexicontent_basicsearch_index as ts ON ts.item_id = i.id AND  MATCH (ts.search_index) AGAINST ('+alpha* +beta*' IN BOOLEAN MODE)") !== false,
        'search: with such a field the per-field basic index is matched');
    $check(strpos($r->match, 'JOIN #__flexicontent_fields as txtf ON txtf.id=ts.field_id AND txtf.published = 1 AND txtf.issearch IN (1,2) AND ' . $levels_ok) !== false,
        'search: the matched rows are of published text-searchable fields that the user may view');
    $check(strpos($r->match, 'ie.search_index') === false && strpos($r->data, 'ie.search_index') === false, 'search: with such a field the merged text is neither matched nor shown');
    $check(strpos($r->data, "COALESCE(GROUP_CONCAT(ts.search_index ORDER BY txtf.ordering ASC SEPARATOR ' '), '') AS text") !== false
        && strpos($r->data, ' LEFT JOIN (#__flexicontent_basicsearch_index as ts JOIN #__flexicontent_fields as txtf ON txtf.id=ts.field_id'
            . ' AND txtf.published = 1 AND txtf.issearch IN (1,2) AND ' . $levels_ok . ') ON ts.item_id = i.id') !== false,
        'search: the shown text is the text of the fields that the user may view');
    $check(substr_count($r->data, 'basicsearch_index') === 1 && strpos($r->data, 'MATCH') === false, 'search: the result text is not limited to the matching rows');
    $check($r->tables === array('flexicontent_basicsearch_index'), 'search: with such a field the words are checked in the per-field index');

    // Advanced index: not changed
    $r = $search(1, '1');
    $adv_join = ' JOIN #__flexicontent_advsearch_index as ts ON ts.item_id = i.id AND ts.field_id IN (12)';
    $adv_fields = ' JOIN #__flexicontent_fields as txtf ON txtf.id=ts.field_id AND txtf.published = 1 AND txtf.isadvsearch IN (1,2) AND ' . $levels_ok;
    $check($r->checks === array(), 'search: the advanced index does not look for hidden basic fields');
    $check(strpos($r->match, $adv_join . " AND  MATCH (ts.search_index) AGAINST ('+alpha* +beta*' IN BOOLEAN MODE) " . $adv_fields) !== false, 'search: the advanced index is matched as before');
    $check(strpos($r->data, $adv_join . $adv_fields . ' WHERE i.id IN (5)') !== false && strpos($r->data, 'LEFT JOIN') === false, 'search: the advanced index text is joined as before');


    /**
     * 2b. Legacy search plugin (Joomla standard search view): the main category counts together with its parents, and a
     * result that is listed although the user may not view the item gives no text
     */

    eval('use Joomla\String\StringHelper; final class FLEXIadvsearchHelper { public static '
        . methodSource(file_get_contents(JPATH_ROOT . '/site/helpers/search.php'), 'checkNoHtml') . ' }');
    $check(!FLEXIadvsearchHelper::checkNoHtml((object) ['title' => '<script>alpha</script>'], 'alpha', ['title']),
        'legacy search ignores terms inside scripts');

    eval('final class LegacySearchFixture {
            public $params;
            public function _getAreas() { return array("FlexisearchTitle" => "Title", "FlexisearchDesc" => "Text"); }
            public function _getContentTypes() { return array("FlexisearchType7" => "Type"); }
            public ' . methodSource(file_get_contents(JPATH_ROOT . '/plugins/search/flexisearch/flexisearch.php'), 'onContentSearch') . '
        }');

    $legacy_db = new DbFixture;
    $legacy_rows = array();
    $legacy_db->answer = static function ($kind, $sql) use (&$legacy_rows) { return $kind === 'list' ? $legacy_rows : null; };
    $legacy_row = static function ($id, $has_access) {
        return (object) array('id' => $id, 'title' => 'alpha', 'type_id' => 7, 'state' => 1, 'slug' => $id . ':alpha', 'catslug' => '3:cat', 'language' => '*', 'tagname' => 'tag',
            'text' => 'intro text and full text', 'metakey' => 'keys', 'metadesc' => 'description', 'field' => 'field value', 'has_access' => $has_access);
    };
    $legacy = static function ($show_noauth) use ($legacy_db, &$legacy_rows, $legacy_row) {
        \Joomla\CMS\Factory::$db = $legacy_db;
        \Joomla\CMS\Factory::$app->params = new ParamsFixture(array('show_noauth' => $show_noauth));
        $legacy_db->queries = array();
        $legacy_rows = array($legacy_row(5, '1'), $legacy_row(6, '0'));
        $fixture = new LegacySearchFixture;
        $fixture->params = new class { public function def($k, $d = null) { return $d; } public function get($k, $d = null) { return $d; } };

        return (object) array('list' => $fixture->onContentSearch('alpha', 'all'), 'sql' => end($legacy_db->queries));
    };
    // The categories of DbFixture::$categories whose path is published and viewable, and those whose path is published
    $path_all  = 'i.catid IN (3,4)';
    $path_published = 'i.catid IN (3,4,8)';

    // Unauthorised items are not listed: the parents of the main category must be published and viewable
    $r = $legacy(0);
    $where = substr($r->sql, strpos($r->sql, ' FROM #__content AS i '));
    $check(strpos($where, ' AND ' . $path_all) !== false, 'legacy search: the parents of the main category do not limit the list');
    $check(strpos($r->sql, ', 1 AS has_access') !== false && strpos($where, 'c.access IN (0,1,5)') !== false && strpos($where, 'i.access IN (0,1,5)') !== false,
        'legacy search: the levels of item, category and type stopped limiting the list');
    $check(count($r->list) === 2 && $r->list[5]->text === 'intro text and full text', 'legacy search: a result of a viewable item lost its text');

    // "Unauthorised items: Show": a text search still lists only the items that the user may view, so the query is the same
    $r = $legacy(1);
    $where = substr($r->sql, strpos($r->sql, ' FROM #__content AS i '));
    $check(strpos($where, ' AND ' . $path_all) !== false && strpos($where, 'c.access IN (0,1,5)') !== false && strpos($where, 'i.access IN (0,1,5)') !== false
        && strpos($r->sql, ', 1 AS has_access') !== false && strpos($r->sql, 'END AS has_access') === false,
        'legacy search: a text search lists items that the user may not view when unauthorised items are listed');
    $check($r->list[5]->text === 'intro text and full text' && $r->list[5]->field === 'field value', 'legacy search: a viewable item lost its text when unauthorised items are listed');

    // A row without access (the stand-in returns one) still gives no text
    $check($r->list[6]->text === '' && $r->list[6]->metakey === '' && $r->list[6]->metadesc === '' && $r->list[6]->field === '',
        'legacy search: a result that the user may not view gives text, meta data or a field value');
    $check($r->list[6]->title === 'alpha' && $r->list[6]->href !== '', 'legacy search: a result that the user may not view lost its title or link');
    \Joomla\CMS\Factory::$app->params = new ParamsFixture;


    /**
     * 3. Item lists: the main category and its ancestors must be published and viewable
     */

    // 1 (unpublished) > 2 > 3,  4 (unpublished),  5,  6 (Registered) > 7,  8 (trashed) > 9,  10 (access 0) > 11
    $cat = static function ($id, $published, $access, array $ancestors) {
        return (object) array('id' => $id, 'published' => $published, 'access' => $access, 'ancestorsarray' => array_merge($ancestors, array($id)));
    };
    $tree = array(
        1 => $cat(1, 0, 1, array()), 2 => $cat(2, 1, 1, array(1)), 3 => $cat(3, 1, 1, array(1, 2)),
        4 => $cat(4, 0, 1, array()), 5 => $cat(5, 1, 1, array()),
        6 => $cat(6, 1, 2, array()), 7 => $cat(7, 1, 1, array(6)),
        8 => $cat(8, -2, 1, array()), 9 => $cat(9, 1, 1, array(8)),
        10 => $cat(10, 1, 0, array()), 11 => $cat(11, 1, 1, array(10)),
    );

    $models = array(
        'category'   => file_get_contents(JPATH_ROOT . '/site/models/category.php'),
        'tags'       => file_get_contents(JPATH_ROOT . '/site/models/tags.php'),
        'favourites' => file_get_contents(JPATH_ROOT . '/site/models/favourites.php'),
    );

    eval('final class CategoryListFixture {
            public $_params; public $_layout = "tags"; public $_tagid = 4; public $_authorid = 0; public $_uid = 0; public $_id = 0;
            public $_ids = array(); public $_excl_ids = array();
            public $_active_filts = array(); public $_active_search = ""; public $_active_ai = ""; public $_listall = 0;
            public function getState($k) { return "com_flexicontent"; }
            public function _buildFiltersWhere() { return array(); }
            public function _buildAlphaIndexWhere() { return ""; }
            public function sql() { $GLOBALS["fc_catview"] = array(); return $this->_buildItemWhere(); }
            ' . methodSource($models['category'], '_buildItemWhere') . methodSource($models['category'], '_getClosedPathCats') . '
        }
        final class TagsListFixture {
            public $_params; public $_id = 4;
            public function getState($k) { return null; }
            public function sql() { return $this->_buildQuery(); }
            ' . methodSource($models['tags'], '_buildQuery') . methodSource($models['tags'], '_buildItemOrderBy')
              . methodSource($models['tags'], '_buildItemWhere') . methodSource($models['tags'], '_getClosedPathCats') . '
        }
        final class FavouritesListFixture {
            public $_params;
            public function getState($k) { return null; }
            public function sql() { return $this->_buildQuery(); }
            ' . methodSource($models['favourites'], '_buildQuery') . methodSource($models['favourites'], '_buildItemOrderBy')
              . methodSource($models['favourites'], '_buildItemWhere') . methodSource($models['favourites'], '_getClosedPathCats') . '
        }');

    \Joomla\CMS\Factory::$db = new DbFixture;
    $user = \Joomla\CMS\Factory::$app->user;

    $published  = ' AND ( ( c.published = 1 AND i.catid NOT IN (1,2,3,4,8,9) ) )';
    $accessible = ' AND  i.access IN (0,1,5) AND i.catid NOT IN (6,7)';

    foreach (array('category' => 'CategoryListFixture', 'tags' => 'TagsListFixture', 'favourites' => 'FavouritesListFixture') as $name => $class)
    {
        $GLOBALS['globalcats'] = $tree;
        \Joomla\CMS\Factory::$app->input->v = array();
        \Joomla\CMS\Access\Access::$levels = array(1, 5);
        $user->id = 0; $user->can = false;

        $model = new $class;
        $model->_params = new ParamsFixture;

        // The categories that the item view refuses: by published state of the path, by view levels of the path
        $check($model->_getClosedPathCats() === array(1, 2, 3, 4, 8, 9), $name . ': categories with an unpublished or trashed category in their path');
        $check($model->_getClosedPathCats(array(1, 5)) === array(6, 7), $name . ': categories with a non-viewable category in their path');
        $check($model->_getClosedPathCats(array(1, 2)) === array(), $name . ': no category is closed for a user having the levels of all paths');

        // Guest
        $sql = $model->sql();
        if ($name === 'favourites') $check(strpos($sql, 'i.id IN (21)') !== false, 'Guest list includes the cookie favourite');
        $check(strpos($sql, $published) !== false, $name . ': the list requires a published main category path');
        $check(strpos($sql, $accessible) !== false, $name . ': the list requires a viewable main category path');

        // A logged user gets the same exception as for the state of the items: the owned items
        $user->id = 42;
        $sql = $model->sql();
        if ($name === 'favourites') $check(strpos($sql, 'i.id IN (21)') === false && strpos($sql, 'fav.userid = 42') !== false, 'Signed-in list ignores the guest cookie');
        $check(strpos($sql, ' AND ( ( c.published = 1 AND i.catid NOT IN (1,2,3,4,8,9) )  OR i.created_by = 42)') !== false, $name . ': owned items are listed regardless of the category state');
        $check(strpos($sql, $accessible) !== false, $name . ': owned items still need a viewable main category path');
        $user->id = 0;

        // Listing of unauthorized items enabled: no access condition at all, as before
        $model->_params = new ParamsFixture(array('show_noauth' => 1));
        $sql = $model->sql();
        $check(strpos($sql, $published) !== false && strpos($sql, 'NOT IN (6,7)') === false && strpos($sql, ' AND  i.access IN') === false,
            $name . ': listing unauthorized items skips only the access conditions');

        // ... but not together with a text filter: the text of an item that the user may not view must not decide what is listed
        \Joomla\CMS\Factory::$app->input->v = array('filter' => 'tonight');
        $sql = $model->sql();
        $check(strpos($sql, $published) !== false && strpos($sql, $accessible) !== false, $name . ': a text filter lists unauthorized items');
        \Joomla\CMS\Factory::$app->input->v = array('filter' => '   ');
        $check(strpos($model->sql(), ' AND  i.access IN') === false, $name . ': an empty text filter changes the listing of unauthorized items');
        \Joomla\CMS\Factory::$app->input->v = array();

        // Users that may list items in any state
        $model->_params = new ParamsFixture(array('use_list_items_in_any_state_acl' => 1));
        $user->can = true;
        $sql = $model->sql();
        $check(strpos($sql, 'c.published') === false && strpos($sql, $accessible) !== false, $name . ': the any-state privilege also covers the category state');
        $user->can = false;

        // All categories published and public: only the direct check of the main category is added
        $GLOBALS['globalcats'] = array(5 => $tree[5], 10 => $tree[10], 11 => $tree[11]);
        $model->_params = new ParamsFixture;
        $sql = $model->sql();
        $check(strpos($sql, ' AND ( ( c.published = 1 ) )') !== false && strpos($sql, 'NOT IN') === false, $name . ': no category list is added when no path is closed');

        // The text filter of the tags and favourites lists is built by the helper of the category text filter and the search view
        if ($name !== 'category')
        {
            foreach (array(array('all', ''), array('any', ''), array('exact', ''), array('all', 'vvv')) as list($phrase, $prefix))
            {
                \Joomla\CMS\Factory::$app->input->v = array('filter' => 'tonight un', 'searchphrase' => $phrase);
                flexicontent_db::$searches = array();
                $model->_params = new ParamsFixture(array('add_search_prefix' => $prefix ? 1 : 0));
                $sql = $model->sql();
                $text = $prefix . 'tonight ' . $prefix . 'un';
                $check(flexicontent_db::$searches === array(array($phrase, $text, explode(' ', $text), 'ie.search_index', 'flexicontent_items_ext', $prefix)),
                    $name . ': the text filter (' . $phrase . ($prefix ? ', search prefix' : '') . ') is built by the shared helper');
                $check(strpos($sql, " AND  MATCH (ie.search_index) AGAINST ('+" . str_replace(' ', '* +', $text) . "*' IN BOOLEAN MODE) ") !== false, $name . ': the condition of the helper is in the list query');
                $check(\Joomla\CMS\Factory::$app->input->v['prefixwords'] === '', $name . ': the words of the notice are handed to the request');
            }
        }
    }

    restore_error_handler();

    if ($failures) { fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL . count($failures) . ' of ' . $checks . " checks failed\n"); exit(1); }
    echo $checks . " checks passed\n";
}
