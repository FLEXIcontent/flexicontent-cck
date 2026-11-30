<?php
/**
 * Second review fixes: the Apps manager import and the tables of Joomla (user groups, categories), the user and group
 * record views, and what a list in JSON format gives of an item that the visitor may not view.
 * Runs the real methods with doubles; no Joomla, no database.
 */
namespace {
    define('_JEXEC', 1);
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
        return $method;
    }
    $source = function ($path) use ($root) { return str_replace("\r\n", "\n", file_get_contents($root . '/' . $path)); };


    // 1. Apps manager import: user groups and categories are tables of Joomla
    $appsman = $source('admin/controllers/appsman.php');
    $check(preg_match('/static \$core_tree_tables = array\(.*?\n\t\);/s', $appsman, $declared) === 1, 'import: the Joomla tables are declared');
    eval('final class ImportFixture { ' . $declared[0] . ' public static ' . methodSource($appsman, 'canImportTable')
        . ' public static ' . methodSource($appsman, 'canImportColumn') . ' public static ' . methodSource($appsman, 'placeImportedTreeRows')
        . ' public static ' . methodSource($appsman, 'createImportedCategoryAssets') . ' }');

    foreach (array('usergroups', 'categories') as $table) {
        $check(!ImportFixture::canImportTable($table, false), 'import: ' . $table . ' rows are not added for a user who is not a Super User');
        $check(ImportFixture::canImportTable($table, true), 'import: ' . $table . ' rows are added for a Super User');
        foreach (array('lft', 'rgt', 'LFT', 'Rgt') as $col) {
            $check(!ImportFixture::canImportColumn($table, $col), 'import: ' . $table . '.' . $col . ' is never taken from the file');
        }
        $check(ImportFixture::canImportColumn($table, 'title') && ImportFixture::canImportColumn($table, 'parent_id'), 'import: ' . $table . ' title and parent are read from the file');
    }
    foreach (array('level', 'path', 'asset_id') as $col) {
        $check(!ImportFixture::canImportColumn('categories', $col), 'import: categories.' . $col . ' is never taken from the file');
    }
    foreach (array('flexicontent_fields', 'flexicontent_types') as $table) {
        $check(ImportFixture::canImportTable($table, false) && ImportFixture::canImportColumn($table, 'lft') && ImportFixture::canImportColumn($table, 'attribs'),
            'import: ' . $table . ' rows and columns are not limited by this rule');
    }

    // The place of the new rows in the tree: Joomla calculates it from the parent, and the parent is a row that exists
    final class TreeDb {
        public $rows, $updates = array();
        private $sql;
        public function __construct(array $rows) { $this->rows = $rows; }
        public function setQuery($sql, $offset = 0, $limit = 0) { $this->sql = $sql; return $this; }
        public function loadResult() {
            if (preg_match('/^SELECT id FROM #__\w+ WHERE parent_id = 0 ORDER BY id ASC$/', $this->sql)) {
                $top = array_keys(array_filter($this->rows, static function ($parent) { return $parent === 0; }));
                sort($top);
                return $top ? $top[0] : null;
            }
            if (preg_match('/^SELECT id FROM #__\w+ WHERE id = (\d+)$/', $this->sql, $m)) return isset($this->rows[(int) $m[1]]) ? (int) $m[1] : null;
            throw new RuntimeException('unexpected query: ' . $this->sql);
        }
        public function execute() {
            if (!preg_match('/^UPDATE #__\w+ SET parent_id = (\d+) WHERE id = (\d+)$/', $this->sql, $m)) throw new RuntimeException('unexpected statement: ' . $this->sql);
            $this->rows[(int) $m[2]] = (int) $m[1];
            $this->updates[(int) $m[2]] = (int) $m[1];
            return true;
        }
    }
    final class TreeTable { public $rebuilt = 0; public function rebuild() { $this->rebuilt++; return true; } }

    // Site groups: 1 Public (top), 2 Registered, 8 Super Users. New rows 20 to 24, with the parents that the file had
    $db   = new TreeDb(array(1 => 0, 2 => 1, 8 => 1, 20 => 55, 21 => 50, 22 => 2, 23 => 999, 24 => 54, 25 => 0));
    $tree = new TreeTable;
    ImportFixture::placeImportedTreeRows($db, 'usergroups', array('50' => 20, '55' => 21, '51' => 22, '52' => 23, '54' => 24, '56' => 25), array(20 => 55, 21 => 50, 22 => 2, 23 => 999, 24 => 54, 25 => 0), $tree);
    $check($db->updates[20] === 21 && $db->updates[21] === 20, 'import: a parent that is in the file becomes the new copy of that parent');
    $check($db->updates[22] === 2, 'import: a parent that is not in the file but exists on the site is kept');
    $check($db->updates[23] === 1, 'import: a parent that does not exist becomes the top of the tree');
    $check($db->updates[24] === 1, 'import: a row is never its own parent');
    $check($db->updates[25] === 1, 'import: an imported row is never a second top of the tree');
    $check($tree->rebuilt === 1, 'import: Joomla rebuilds the tree columns once');
    $db = new TreeDb(array(1 => 0)); $tree = new TreeTable;
    ImportFixture::placeImportedTreeRows($db, 'flexicontent_fields', array('5' => 6), array(6 => 0), $tree);
    ImportFixture::placeImportedTreeRows($db, 'usergroups', array(), array(), $tree);
    $check($db->updates === array() && $tree->rebuilt === 0, 'import: other tables and an import without such rows are left alone');

    // The import loop uses these rules before a row is stored
    $import = methodSource($appsman, 'import');
    $loop   = substr($import, strpos($import, "case 'processxml':"));
    $gate   = strpos($loop, "self::canImportTable(\$table_name, \$user->authorise('core.admin'))");
    $column = strpos($loop, 'self::canImportColumn($table_name, $col)');
    $insert = strpos($loop, "\$db->insertObject('#__'.\$table_name, \$obj);");
    $place  = strpos($loop, 'self::placeImportedTreeRows(');
    $check($gate !== false && $column !== false && $insert !== false && $place !== false && $gate < $column && $column < $insert && $insert < $place,
        'import: the table rule and the column rule come before the row is stored, the tree is rebuilt after');
    $check(strpos($source('admin/language/en-GB/en-GB.com_flexicontent.ini'), 'FLEXI_APPSMAN_IMPORT_TABLE_NEEDS_SUPER_USER=') !== false, 'import: the notice for the skipped rows has a text');

    // An imported category gets its own permission asset: under the asset of its parent category, or under the asset of
    // the component at the first level. (Found on a test site: without it the category had no asset at all)
    final class AssetDb {
        public $cats, $assets, $queries = array();
        private $sql;
        public function __construct(array $cats, array $assets) { $this->cats = $cats; $this->assets = $assets; }
        public function quote($text) { return "'" . addslashes($text) . "'"; }
        public function setQuery($sql, $offset = 0, $limit = 0) { $this->sql = $sql; $this->queries[] = $sql; return $this; }
        public function loadObjectList() {
            if (!preg_match('/^SELECT id, parent_id, extension, title FROM #__categories WHERE id IN \(([\d,]+)\) AND \(asset_id IS NULL OR asset_id = 0\) ORDER BY lft ASC$/', $this->sql, $m)) throw new RuntimeException('unexpected query: ' . $this->sql);
            $rows = array();
            foreach (explode(',', $m[1]) as $id) if (isset($this->cats[(int) $id]) && !$this->cats[(int) $id]->asset_id) $rows[] = clone $this->cats[(int) $id];
            usort($rows, static function ($a, $b) { return $a->lft <=> $b->lft; });
            return $rows;
        }
        public function loadResult() {
            if (preg_match('/^SELECT a\.id FROM #__categories AS c JOIN #__assets AS a ON a\.id = c\.asset_id WHERE c\.id = (\d+) AND c\.parent_id > 0$/', $this->sql, $m)) {
                $c = $this->cats[(int) $m[1]] ?? null;
                return $c && $c->parent_id > 0 && isset($this->assets[$c->asset_id]) ? $c->asset_id : null;
            }
            if (preg_match("/^SELECT id FROM #__assets WHERE name = '([\w.]+)'$/", $this->sql, $m)) return array_search($m[1], $this->assets, true) ?: null;
            throw new RuntimeException('unexpected query: ' . $this->sql);
        }
        public function execute() {
            if (!preg_match('/^UPDATE #__categories SET asset_id = (\d+) WHERE id = (\d+)$/', $this->sql, $m)) throw new RuntimeException('unexpected statement: ' . $this->sql);
            $this->cats[(int) $m[2]]->asset_id = (int) $m[1];
            return true;
        }
    }
    final class AssetFixture {
        public static $db, $stored = array(), $fail = array();
        public $id = 0, $parent_id, $name, $title, $rules, $location;
        public function loadByName($name) { $id = array_search($name, self::$db->assets, true); if ($id) { $this->id = $id; $this->rules = '{"core.edit":{"2":1}}'; } return (bool) $id; }
        public function setLocation($parent, $position) { $this->location = array($parent, $position); }
        public function check() { return true; }
        public function store() {
            if (in_array($this->name, self::$fail, true)) return false;
            if (!$this->id) $this->id = max(array_keys(self::$db->assets)) + 1;
            self::$db->assets[$this->id] = $this->name;
            self::$stored[$this->name] = array('parent' => $this->parent_id, 'location' => $this->location, 'title' => $this->title, 'rules' => $this->rules);
            return true;
        }
    }
    $cat = static function ($id, $parent, $lft, $asset, $title, $extension = 'com_content') { return (object) array('id' => $id, 'parent_id' => $parent, 'lft' => $lft, 'asset_id' => $asset, 'title' => $title, 'extension' => $extension); };
    // Site: root 1, category 22 (asset 60). New rows: 41 under 22, 42 under 41, 43 at the first level, 44 of another extension without component asset
    $adb = AssetFixture::$db = new AssetDb(
        array(1 => $cat(1, 0, 0, 0, 'ROOT', 'system'), 22 => $cat(22, 1, 1, 60, 'Estate'), 41 => $cat(41, 22, 2, 0, 'Parent'), 42 => $cat(42, 41, 3, 0, 'Child'), 43 => $cat(43, 1, 9, 0, 'First level'), 44 => $cat(44, 1, 11, 0, 'Other', 'com_other')),
        array(1 => 'root.1', 8 => 'com_content', 60 => 'com_content.category.22'));
    $made = ImportFixture::createImportedCategoryAssets($adb, array(42, '41', 43, 44, 0, 'x'), static function () { return new AssetFixture; });
    $stored = AssetFixture::$stored;
    $check($made === 3, 'import: three of the four new categories get an asset');
    $check(isset($stored['com_content.category.41']) && $stored['com_content.category.41']['parent'] === 60 && $stored['com_content.category.41']['location'] === array(60, 'last-child'),
        'import: the asset of a new category lies under the asset of its parent category');
    $check(isset($stored['com_content.category.42']) && $stored['com_content.category.42']['parent'] === $adb->cats[41]->asset_id && $adb->cats[41]->asset_id > 60,
        'import: the asset of a new child lies under the new asset of its new parent (parents are done first)');
    $check(isset($stored['com_content.category.43']) && $stored['com_content.category.43']['parent'] === 8, 'import: a category of the first level lies under the asset of the component');
    $check(!isset($stored['com_other.category.44']) && $adb->cats[44]->asset_id === 0, 'import: no asset is made when neither a parent asset nor a component asset exists');
    $check($adb->cats[41]->asset_id && $adb->cats[42]->asset_id && $adb->cats[43]->asset_id && $adb->cats[41]->asset_id !== $adb->cats[42]->asset_id, 'import: each category row gets the number of its own asset');
    $check($stored['com_content.category.41']['title'] === 'Parent' && $stored['com_content.category.41']['rules'] === '{}', 'import: a new asset has the title of the category and no rules of its own');
    $check($adb->cats[22]->asset_id === 60 && !isset($stored['com_content.category.22']), 'import: a category that has an asset is left alone');
    // An asset of that name that exists already (left behind earlier) is used again and keeps its rules; a failing store leaves the row without asset
    $adb = AssetFixture::$db = new AssetDb(array(22 => $cat(22, 1, 1, 60, 'Estate'), 50 => $cat(50, 22, 2, 0, 'Again'), 51 => $cat(51, 22, 4, 0, 'Fails')),
        array(8 => 'com_content', 60 => 'com_content.category.22', 77 => 'com_content.category.50'));
    AssetFixture::$stored = array(); AssetFixture::$fail = array('com_content.category.51');
    $made = ImportFixture::createImportedCategoryAssets($adb, array(50, 51), static function () { return new AssetFixture; });
    $check($made === 1 && $adb->cats[50]->asset_id === 77 && AssetFixture::$stored['com_content.category.50']['rules'] === '{"core.edit":{"2":1}}' && $adb->cats[51]->asset_id === 0,
        'import: an asset of that name is used again; a store that fails leaves the row as it was');
    $check(ImportFixture::createImportedCategoryAssets($adb, array()) === 0, 'import: no new categories, nothing to do');
    $assets = strpos($loop, "self::createImportedCategoryAssets(\$db, array_keys(\$file_parents));");
    $check($assets !== false && $assets > $place && strpos(substr($loop, $place, $assets - $place), "if (\$table_name === 'categories')") !== false, 'import: the assets are made after the tree is rebuilt, for categories only');


    // 2. User and group record views: the right is checked by the view itself, before the record is loaded,
    //    because more than one controller can display it
    foreach (array('user' => 'CanAuthors', 'group' => 'CanGroups') as $view => $right) {
        $display = methodSource($source('admin/views/' . $view . '/view.html.php'), 'display');
        $guard   = strpos($display, 'if (empty($perms->' . $right . '))');
        $refuse  = strpos($display, "throw new \\RuntimeException(\\Joomla\\CMS\\Language\\Text::_('JERROR_ALERTNOAUTHOR'), 403);");
        $loads   = array_filter(array(strpos($display, '$this->getModel()'), strpos($display, "\$this->get('Item')"), strpos($display, "\$this->get('Form')")),
            static function ($position) { return $position !== false; });
        $check($guard !== false && $refuse !== false && $loads && $guard < $refuse && $refuse < min($loads), $view . ' form: refused with 403 without ' . $right . ', before the record or the form is read');
    }
    $perm = $source('site/helpers/permission.php');
    $check(strpos($perm, "\$permission->CanAuthors   = \$user->authorise('core.manage', 'com_users');") !== false
        && strpos($perm, "\$permission->CanGroups    = \$user->authorise('core.admin', 'com_users');") !== false, 'user and group forms: these rights are the rights of the Users component');


    // 3. An item that a list shows although the visitor may not view it ("Unauthorised items: Show"): the teaser only
    eval('final class SecurityFixture { public static ' . methodSource($source('site/classes/helpers/security.php'), 'redactUnauthorisedItem') . ' }');
    $make = static function ($has_access) {
        return (object) array('id' => 5, 'title' => 'TITLE', 'alias' => 'title', 'introtext' => 'INTRO', 'fulltext' => 'FULL', 'text' => 'INTROFULL', 'metakey' => 'KEY', 'metadesc' => 'DESC',
            'metadata' => '{"robots":"x"}', 'fieldvalues' => array(7 => array('FIELD VALUE')), 'catid' => 3, 'has_access' => $has_access);
    };
    $item = $make(0);
    $check(SecurityFixture::redactUnauthorisedItem($item) === true, 'unauthorised item: it is reduced');
    $json = json_encode($item);
    foreach (array('FULL', 'KEY', 'DESC', 'robots', 'FIELD VALUE') as $marker) {
        $check(strpos($json, $marker) === false, 'unauthorised item: ' . $marker . ' is not given');
    }
    $check($item->title === 'TITLE' && $item->introtext === 'INTRO' && $item->text === 'INTRO' && $item->catid === 3, 'unauthorised item: title, intro text and category stay, as in the list');
    $item = $make('0');
    $check(SecurityFixture::redactUnauthorisedItem($item) === true && !isset($item->fulltext), 'unauthorised item: the value of the query (text 0) counts too');
    foreach (array(1, '1') as $allowed) {
        $item = $make($allowed);
        $check(SecurityFixture::redactUnauthorisedItem($item) === false && json_encode($item) === json_encode($make($allowed)), 'viewable item: nothing is removed');
    }
    $item = $make(0); unset($item->has_access);
    $check(SecurityFixture::redactUnauthorisedItem($item) === false && $item->fulltext === 'FULL', 'an item of a query without the access column is left alone');
    $check(SecurityFixture::redactUnauthorisedItem(null) === false, 'no item, nothing to do');

    $view   = methodSource($source('site/views/category/view.json.php'), 'display');
    $core   = strpos($view, 'flexicontent_security::redactCoreFields($item);');
    $teaser = strpos($view, 'flexicontent_security::redactUnauthorisedItem($item);');
    $output = strpos($view, 'json_encode( $items )');
    $check($core !== false && $teaser !== false && $output !== false && $core < $teaser && $teaser < $output, 'category JSON: every item goes through it before the output');
    $check(strpos($source('site/models/category.php'), 'END AS has_access') !== false && strpos($source('site/models/category.php'), '1 AS has_access') !== false,
        'category list: the query gives the access column in both modes');
    $search = $source('site/views/search/view.html.php');
    $blank  = strpos($search, "if (isset(\$result->has_access) && !\$result->has_access)\n\t\t\t\t{\n\t\t\t\t\t\$result->text = '';");
    $check($blank !== false && $blank < strpos($search, 'FLEXIadvsearchHelper::prepareSearchContent( $result->text'), 'search results: no excerpt of the indexed text of an item that may not be viewed');



    // 4. Thumbnail cache: one set of limits for the whole cache folder, whatever host name the request used
    $prefix_lines = array();
    foreach (explode("\n", $source('site/librairies/phpthumb/phpThumb.config.php')) as $line) {
        if (strpos(ltrim($line), "\$PHPTHUMB_CONFIG['cache_prefix']") === 0) $prefix_lines[] = trim($line);
    }
    $check($prefix_lines === array("\$PHPTHUMB_CONFIG['cache_prefix'] = 'phpThumb_cache_';"), 'thumbnail cache: the file name prefix is a fixed text, without the host name of the request');
    $class = $source('site/librairies/phpthumb/phpthumb.class.php');
    $check(strpos($class, "preg_match('#'.preg_quote(\$this->config_cache_prefix).'#i', \$fullfilename)") !== false,
        'thumbnail cache: the clean-up counts every file that has the prefix in its name, so files stored under a host name are counted too');


    // 5. Guest submission with the "account via submit" field: its mail counts against the mail allowance
    final class flexicontent_security {
        public static $calls = array(), $refuse = null;
        public static function consumeMailAttempt($scope) { self::count('attempt:' . $scope); }
        public static function consumeMailSendQuota($scope) { self::count('send:' . $scope); }
        private static function count($call) { self::$calls[] = $call; if (self::$refuse !== null && count(self::$calls) > self::$refuse) throw new \RuntimeException('Too many mail requests. Please try again later.', 429); }
    }
    $plugin  = $source('plugins/flexicontent_fields/account_via_submit/account_via_submit.php');
    $counter = methodSource($plugin, 'consumeSubmitMailAllowance');
    $check(strpos($counter, "require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/security.php';") !== false, 'guest submission mail: the limiter is loaded by the method itself');
    eval('final class SubmitMailFixture { public static ' . str_replace("require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/security.php';", '', $counter) . ' }');
    $allow = static function ($mails, $refuse = null) { flexicontent_security::$calls = array(); flexicontent_security::$refuse = $refuse; return SubmitMailFixture::consumeSubmitMailAllowance($mails); };
    $check($allow(0) === true && flexicontent_security::$calls === array(), 'guest submission mail: a field that sends nothing is not counted');
    $check($allow(1) === true && flexicontent_security::$calls === array('attempt:guest-submit', 'send:guest-submit'), 'guest submission mail: one mail is one attempt of the visitor and one mail of the site');
    $check($allow(2) === true && flexicontent_security::$calls === array('attempt:guest-submit', 'send:guest-submit', 'send:guest-submit'), 'guest submission mail: the account mail and the edit link mail are both counted');
    $check($allow(2, 0) === false, 'guest submission mail: refused when the visitor has used up the attempts');
    $check($allow(2, 2) === false, 'guest submission mail: refused when the site allowance does not cover every mail of the submission');
    $save    = methodSource($plugin, 'onBeforeSaveField');
    $counted = strpos($save, 'if (!static::consumeSubmitMailAllowance($mails))');
    $refused = strpos($save, "Text::_('FLEXI_ACCOUNT_V_SUBMIT_TOO_MANY_SUBMISSIONS'), 'error');\n\t\t\treturn false;");
    $check($counted !== false && $refused !== false && $counted < $refused && $refused < strpos($save, 'FROM #__users WHERE email')
        && $refused < strpos($save, '$this->registerUser(') && $refused < strpos($save, '$this->sendEditCoupon('),
        'guest submission mail: counted before the address is looked up, before an account is made and before any mail is sent; a refusal stops the save');
    $check(strpos($save, "\$mails = ((int) \$field->parameters->get('create_accounts', 0) ? 1 : 0) + ((int) \$field->parameters->get('create_coupons', 0) ? 1 : 0);") !== false,
        'guest submission mail: the number of mails follows the two options of the field');
    $check(strpos($source('plugins/flexicontent_fields/account_via_submit/en-GB.plg_flexicontent_fields_account_via_submit.ini'), 'FLEXI_ACCOUNT_V_SUBMIT_TOO_MANY_SUBMISSIONS=') !== false,
        'guest submission mail: the refusal has a text');

    if ($failures) { fwrite(STDERR, implode("\n", $failures) . "\n" . count($failures) . ' of ' . $checks . " checks failed\n"); exit(1); }
    echo $checks . " checks passed\n";
}
