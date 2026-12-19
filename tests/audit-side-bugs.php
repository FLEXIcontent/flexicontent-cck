<?php
/** Regression cases for the functional findings of the performance audit. */
define('_JEXEC', 1);
define('JPATH_COMPONENT', dirname(__DIR__) . '/site');
error_reporting(E_ALL);
set_error_handler(static function ($level, $message, $file, $line) {
    if ($level & error_reporting()) throw new ErrorException($message, 0, $level, $file, $line);
});
function section($file, $first, $after) {
    $text = file_get_contents(dirname(__DIR__) . '/' . $file);
    $start = strpos($text, $first);
    $end = strpos($text, $after, $start ?: 0);
    if ($start === false || $end === false) throw new RuntimeException("Missing section in $file ($first)");
    return substr($text, $start, $end - $start);
}
function checkCase($name, $callback) {
    global $failures;
    try {
        if (!$callback()) throw new RuntimeException('unexpected result');
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL $name " . $e->getMessage() . "\n";
    }
}
class Context {
    public $values = [];
    public function get($key, $default = null) { return $this->values[$key] ?? $default; }
    public function set($key, $value) { $this->values[$key] = $value; }
    public function getState($key) { return null; }
    public function getSession() { return $this; }
    public static function getApplication() { return $GLOBALS['app']; }
    public function run($code, $args) { extract($args); return eval($code); }
}
class_alias(Context::class, 'Joomla\CMS\Factory');
class TestDb {
    public $pdo, $sql, $updates = 0;
    public function __construct() { $this->pdo = new PDO('sqlite::memory:'); }
    public function setQuery($sql) { $this->sql = str_replace('#__flexicontent_', '', $sql); return $this; }
    public function execute() {
        if (str_starts_with($this->sql, 'UPDATE #__content')) { ++$this->updates; return; }
        $this->pdo->exec($this->sql);
    }
    public function loadColumn() { return $this->pdo->query($this->sql)->fetchAll(PDO::FETCH_COLUMN); }
    public function loadObjectList($key) {
        $result = [];
        foreach ($this->pdo->query($this->sql)->fetchAll(PDO::FETCH_OBJ) as $row) $result[$row->$key] = $row;
        return $result;
    }
}
$failures = 0;
$app = new Context;
$items = 'admin/models/items.php';
$image = 'plugins/flexicontent_fields/image/image.php';

checkCase('3 import targets both media and secure storage', function () use ($image) {
    $app = (object) ['input' => new Context];
    $code = section($image, '$app->input->set(\'secure\',', '$app->input->set(\'keep\',');
    foreach ([0, 1] as $target_dir) {
        eval($code);
        if ($app->input->get('secure') !== $target_dir) return false;
    }
    return true;
});

checkCase('3 reuse a stored image only in its own folder and under the stored name', function () {
    $file = 'admin/controllers/filemanager.php';
    $is_importcsv = true;
    $source = '/images/one.png';
    $imported_files = [];
    $remember = section($file, '// Add file ID to files imported', '$added[]');
    $lookup = section($file, 'if ($is_importcsv && isset($imported_files', "\n\t\t\t\t}") . '}';
    foreach ([0,1,0,1] as $n=>$secure) {
        $file_ids = [];
        $filename = 'one-1.png';
        eval('do { ' . $lookup . ' } while (false);');
        $filename = 'stored-' . $secure . '.png';
        if ($n < 2) {
            if ($file_ids) return false;
            $file_ids[$filename] = 11 + $secure;
            eval($remember);
        } elseif ($file_ids !== [$filename => 11 + $secure]) return false;
    }
    return true;
});

checkCase('4 guest favourites keep IDs and types, skipping existing records', function () {
    require_once JPATH_COMPONENT . '/classes/helpers/favs.php';
    $file = 'plugins/system/flexisystem/flexisystem.php';
    $db = new TestDb;
    $db->pdo->exec('CREATE TABLE favourites(itemid,userid,type,UNIQUE(itemid,userid,type)); INSERT INTO favourites VALUES(23,7,0)');
    $guest = new flexicontent_favs;
    $guest->records = new stdClass;
    foreach ([23, 41, 56] as $id) $guest->toggleIsFavoured('item', $id);
    $guest->toggleIsFavoured('category', 41);
    $code = section($file, '$types = array(\'item\' => 0, \'category\' => 1);', '// Clear cookie');
    $fixture = new class extends Context {
        public $db;
        public function _addfavs($type, $item_ids, $user_id) {
            $db = $this->db;
            eval(section('plugins/system/flexisystem/flexisystem.php', 'if (!is_array($item_ids)) {', "\n\t}\n"));
        }
    };
    $fixture->db = $db;
    $fixture->run($code, ['db' => $db, 'fcfavs' => $guest->getRecords(), 'user' => (object) ['id' => 7]]);
    return $db->pdo->query('SELECT itemid,type FROM favourites ORDER BY type,itemid')->fetchAll(PDO::FETCH_NUM)
        === [[23,0],[41,0],[56,0],[41,1]];
});

checkCase('5 menu fallback keeps a missing category distinct from a selected one', function () {
    $lookup = section('site/router.php', '$menuId = FlexicontentHelperRoute::getItemRoute', '$menu = Factory::getApplication()');
    $lookup = str_replace('FlexicontentHelperRoute::getItemRoute', '$route', $lookup);
    $route = static function ($item, $category, $mode) { return $category; };
    $cid = 9;
    $item = (object) ['catid' => $cid];
    $query = ['id' => 1];
    eval($lookup);
    if ($menuId !== null) return false;
    $query['cid'] = '12:child';
    eval($lookup);
    return $menuId === '12:child';
});
checkCase('5 router and embeds load their helpers before use', function () {
    $router = section('site/router.php', 'function _verifyItemQuery(', 'FlexicontentHelperRoute::getItemRoute');
    $embed = section('site/classes/helpers/html.php', 'function renderItem(', 'new FlexicontentModelItem');
    return str_contains($router, '/helpers/route.php') && str_contains($embed, '/helpers/route.php')
        && str_contains($embed, '/classes/flexicontent.categories.php');
});
class JUri {
    public static function getInstance() { return new self; }
    public function toString($parts) {
        return 'https://example.test' . (in_array('port', $parts) ? ':8443' : '') . '/news?limitstart=20&tag=5';
    }
}
checkCase('6 pagination retains port and filters', function () {
    eval(section('site/tmpl_common/pagination.php', '$uriClass', '?>'));
    return $baseUrl === 'https://example.test:8443/news?tag=5';
});
checkCase('7 single-category filter accepts scalar, array and empty input', function () use ($items) {
    $code = section($items, '// Category filtering', '// Featured filtering') . 'return $filter_cats;';
    foreach ([[7,7], [[7,8],7], [[], ''], [[[7]], ''], [[93], '']] as [$input,$expected]) {
        $jinput = new Context;
        $jinput->set('filter_cats', $input);
        $args = ['fcform' => true, 'jinput' => $jinput, 'globalcats' => [7 => (object) ['id'=>7]]];
        if ($jinput->run($code, $args) !== $expected) return false;
    }
    return true;
});
checkCase('9 layout keeps numeric counts for the next ordering', function () {
    $file = 'modules/mod_flexicontent/tmpl/news.php';
    $params = new Context;
    $layout = 'news';
    foreach ([0,1] as $mode) {
        $item_column_mode_feat = $item_column_mode_std = $mode;
        $item_width_feat = $item_width_std = '200px';
        eval(section($file, '$item_placement_feat =', '$document = Factory'));
        $style = section($file, '// Module specific styling', '$css =');
        for ($group = 0; $group < 3; $group++) {
            eval($style);
            if ($item_columns_feat !== 3 || $item_columns_std !== 4 ||
                $column_width_feat !== ($mode ? '200px' : '33%') || $column_width_std !== ($mode ? '200px' : '25%')) return false;
        }
    }
    return true;
});
checkCase('10 footer needs an enabled, non-blank link', function () {
    $params = new Context;
    foreach ([[[],0],[['show_more'=>1,'more_link'=>'  '],0],[['more_link'=>'index.php'],0],
        [['show_more'=>1,'more_link'=>'index.php'],1]] as [$params->values,$expected]) {
        eval(section('modules/mod_flexicontent/mod_flexicontent.php', '// module display params', '$more_title'));
        if ($show_more !== $expected) return false;
    }
    return true;
});
checkCase('11 public review tasks use the base controller on an item home page', function () {
    eval('class FlexicontentFields {
        public static function optionalCoreFields() { return ["reviews" => true, "voting" => true]; }
        ' . section('site/classes/flexicontent.fields.php', 'public static function isReviewTask(', 'static function renderFields(') . '
    }');
    $format = 'raw';
    $view = 'item';
    foreach (['getreviewsrefresh'=>'', 'getreviewslist'=>'', 'getreviewform'=>'', 'save'=>'items'] as $task=>$expected) {
        $controller = '';
        eval(section('site/flexicontent.php', '// CASE 1: Use', '// d. Set changes'));
        if ($controller !== $expected) return false;
    }
    return true;
});

checkCase('12 batch move preserves retained category order and removes only dropped categories', function () use ($items) {
    $model = new class extends Context { public $_db; };
    $model->_db = new TestDb;
    $pdo = $model->_db->pdo;
    $pdo->exec('CREATE TABLE cats_item_relations(catid,itemid,ordering DEFAULT 0,UNIQUE(catid,itemid));
        INSERT INTO cats_item_relations VALUES(4,1,17),(5,1,22),(4,2,6)');
    $move = section($items, 'function moveitem(', '// update version table');
    $code = substr($move, strpos($move, "\n\t\t}", strpos($move, 'if (!$item->store())')) + 4);
    foreach ([[5], null] as $seccats) {
        $model->run($code, ['itemid'=>1, 'item'=>(object)['catid'=>6], 'seccats'=>$seccats]);
    }
    return $pdo->query('SELECT * FROM cats_item_relations ORDER BY itemid,catid')->fetchAll(PDO::FETCH_NUM)
        === [[5,1,22],[6,1,0],[4,2,6]];
});

checkCase('13 unset alias follows automatic alias path', function () {
    $row = new class extends Context { public $alias; };
    $code = section('admin/tables/flexicontent_basetable_trait.php', '$alias_is_valid  =', 'if (!$alias_is_valid)');
    return $row->run($code . 'return $alias_is_valid;', ['alias'=>'alias', 'valid_pattern'=>'/^[a-z]+$/']) === 0;
});
checkCase('14 embedded view properties exist before rendering', function () {
    require_once JPATH_COMPONENT . '/classes/helpers/html.php';
    $view = new flexicontent_html;
    foreach (['item','params_saved','params','tmpl','print_link','pageclass_sfx','fields'] as $name) $view->$name = null;
    return true;
});
class FlexicontentHelperRoute {
    public static function getItemRoute($slug, $category, $menu, $item) {
        if ($slug !== $item->slug || $category !== $item->categoryslug || $menu !== 0) {
            throw new RuntimeException('Embedded item lost its own category or inherited the host menu');
        }
        return 'index.php?option=com_flexicontent&view=item&id=' . $slug . '&cid=' . $category;
    }
}
class PrintRouteFixture { public static function _($url) { return $url; } }
class_alias(PrintRouteFixture::class, 'Joomla\CMS\Router\Route');
checkCase('embedded print targets the item independently of the surrounding search', function () {
    $view = new class extends Context { public $print_link; };
    $item = (object) ['slug'=>'201:story', 'categoryslug'=>'20:news'];
    $code = section('site/classes/helpers/html.php', '$itemRoute = FlexicontentHelperRoute::getItemRoute', '$this->pageclass_sfx');
    $view->run($code, ['item'=>$item]);
    return $view->print_link === 'index.php?option=com_flexicontent&view=item&id=201:story&cid=20:news&pop=1&tmpl=component&print=1';
});
checkCase('15 relation filters distinguish zero from no value', function () {
    $code = section('plugins/flexicontent_fields/relation/relation.php', '// Force value to be array', "\n\t\t}");
    foreach ([[null,[]],['0',['0']],[[null],[]],[[''],[]],[['a','b'],['a','b']]] as [$value,$expected]) {
        $filter = (object) ['value'=>$value];
        eval($code);
        if ($filter->value !== $expected) return false;
    }
    return true;
});
class flexicontent_comments { public $db; public function __construct(&$db) { $this->db = $db; } }
checkCase('16 discussion table receives a database variable by reference', function () {
    $code = section('admin/helpers/discussion/discussion.php', "tables/flexicontent_comments.php';", "\n\t}");
    $fixture = new class extends Context { public static function db() { return 42; } };
    return $fixture->run(substr($code, strpos($code, ';')+1), [])->db === 42;
});
class TextFixture { public static function _($key) { return $key; } }
class_alias(TextFixture::class, 'Joomla\CMS\Language\Text');
function jexit($message) { throw new DomainException($message); }
checkCase('17 stale index step fails before logger setup', function () {
    $session = new Context;
    $indexer = 'filemanager_stats';
    $code = section('admin/controllers/filemanager.raw.php', '$records_cnt      =', '$log_namespace =');
    $code = substr($code, strpos($code, "\n"));
    try { eval($code); return false; } catch (DomainException $e) {
        if (!str_starts_with($e->getMessage(), 'fail | ')) return false;
    }
    $session->set($indexer . '_log_filename', 'filemanager.php');
    $session->set($indexer . '_records_to_index', 'encoded');
    eval($code);
    return $log_filename === 'filemanager.php' && $record_ids === 'encoded';
});
checkCase('18 two binds issue one repair per session', function () use ($items) {
    $code = section($items, '// Get invalid cats', '// Calculate item data');
    $model = new class extends Context { public $_db; };
    $model->_db = new TestDb;
    foreach ([1,2] as $expected) {
        $GLOBALS['app'] = new Context;
        for ($i=0; $i<2; $i++) $model->run($code, ['default_cat'=>3]);
        if ($model->_db->updates !== $expected) return false;
    }
    return true;
});
exit($failures ? 1 : 0);
