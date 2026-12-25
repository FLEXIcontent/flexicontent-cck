<?php
// An article that gets another category in Joomla (batch move, article form) leaves its old FLEXIcontent category. Other categories stay.
namespace Joomla\CMS {
    class Factory {
        public static $app, $db;
        static function getApplication() { return self::$app; }
        static function getContainer() { return self::$db; }
    }
}
namespace Joomla\CMS\Component {
    class ComponentHelper { static function getParams($name) { return new class { function get($key, $default = null) { return $default; } }; } }
}
namespace {
    use Joomla\CMS\Factory;
    use Joomla\CMS\Component\ComponentHelper;

    $folder = sys_get_temp_dir() . '/fc-category-move-' . bin2hex(random_bytes(6));
    define('JPATH_ADMINISTRATOR', $folder);
    mkdir($folder . '/components/com_flexicontent/models', 0777, true);
    file_put_contents($folder . '/components/com_flexicontent/models/items.php', '<?php');
    register_shutdown_function(static function () use ($folder) {
        unlink($folder . '/components/com_flexicontent/models/items.php');
        foreach (['/components/com_flexicontent/models', '/components/com_flexicontent', '/components', ''] as $part) rmdir($folder . $part);
    });

    class Db {
        public $pdo, $sql;
        function get($service) { return $this; }
        function setQuery($sql) { $this->sql = str_replace(['#__flexicontent_', '#__'], '', $sql); return $this; }
        function execute() { $this->pdo->exec($this->sql); return true; }
        function loadResult() { $value = $this->pdo->query($this->sql)->fetchColumn(); return $value === false ? null : $value; }
    }
    class FCModelAdmin { static function internalContentEvents() { return false; } }
    class flexicontent_items { public $type_id = 1; function __construct($db) {} function load($id) {} }
    // The item model gives a saved item the stored assignments and its main category
    class FlexicontentModelItem {
        public $changedCustomFields = null;
        function store($data) {
            Factory::$db->pdo->exec("INSERT INTO cats_item_relations SELECT {$data['catid']}, {$data['id']}, 0
                WHERE NOT EXISTS (SELECT 1 FROM cats_item_relations WHERE catid = {$data['catid']} AND itemid = {$data['id']})");
        }
        function mergeJTagsAssignments() {}
    }
    class FlexicontentModelItems {
        function updateItemCountingData($rows, $catid) {
            Factory::$db->pdo->exec('UPDATE items_tmp SET catid = (SELECT catid FROM content AS c WHERE c.id = items_tmp.id)
                WHERE id IN (SELECT id FROM content WHERE catid = ' . (int) $catid . ')');
        }
    }
    trait PluginParts {
        function _updateFileUsage_FcFileBtn_DownloadLinks() {}
        function _isInternalEvent() { return false; }
        function _releaseAuthorQuotaLock() {}
        function _loadFcHelpersAndLanguage() {}
        function _storedCustomFieldValues() { return []; }
    }
    $source = file_get_contents(dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php');
    $methods = '';
    foreach (['_replaceMainCategory', 'onContentAfterSave'] as $name) {
        $start = strpos($source, 'function ' . $name . '(');
        if ($start === false) continue;
        $depth = 0;
        foreach (token_get_all('<?php ' . substr($source, $start)) as $n => $token) {
            if (!$n) continue;
            $methods .= is_array($token) ? $token[1] : $token;
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) ++$depth;
            if ($token === '}' && --$depth === 0) break;
        }
        $methods .= "\n";
    }
    eval('use Joomla\CMS\Factory; use Joomla\CMS\Component\ComponentHelper; class SavePlugin { use PluginParts; ' . $methods . '}');

    $db = Factory::$db = new Db;
    $db->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    Factory::$app = new class { public $input; function getSession() { return $this; } function get($name, $default = null) { return $default; } function __call($name, $arguments) {} };
    Factory::$app->input = new class { public $post; function __construct() { $this->post = $this; } function get($name, $default = null) { return $default; } };
    $db->pdo->exec('CREATE TABLE content (id, catid); CREATE TABLE items_tmp (id, catid);
        CREATE TABLE cats_item_relations (catid, itemid, ordering, UNIQUE (catid, itemid))');
    $plugin = new SavePlugin;

    // stored category, assignments [category => position], new category, assignments afterwards
    $cases = [
        'only category' => [5, [5 => 3], 6, [6 => 0]],
        'other categories stay with their position' => [5, [5 => 3, 7 => 9], 6, [6 => 0, 7 => 9]],
        'the new category was a secondary one' => [5, [5 => 3, 6 => 4], 6, [6 => 4]],
        'same category' => [5, [5 => 3, 7 => 9], 5, [5 => 3, 7 => 9]],
    ];
    foreach ($cases as $name => [$old, $assigned, $new, $expected]) {
        foreach (['batch move', 'article form'] as $way) {
            $db->pdo->exec("DELETE FROM content; DELETE FROM items_tmp; DELETE FROM cats_item_relations;
                INSERT INTO content VALUES (1, $new), (2, 5); INSERT INTO items_tmp VALUES (1, $old), (2, 5); INSERT INTO cats_item_relations VALUES (5, 2, 1)");
            foreach ($assigned as $catid => $ordering) $db->pdo->exec("INSERT INTO cats_item_relations VALUES ($catid, 1, $ordering)");
            $item = (object) ['id' => 1, 'catid' => $new];
            // Joomla's batch move gives the values of Joomla's own fields and no article data
            $plugin->onContentAfterSave('com_content.article', $item, false, $way === 'batch move' ? ['com_fields' => []] : ['id' => 1, 'catid' => $new]);
            $found = $db->pdo->query('SELECT catid, ordering FROM cats_item_relations WHERE itemid = 1 ORDER BY catid')->fetchAll(PDO::FETCH_KEY_PAIR);
            if ($found != $expected) throw new RuntimeException("$way, $name: " . json_encode($found) . ' instead of ' . json_encode($expected));
            if ($db->setQuery('SELECT catid FROM #__flexicontent_items_tmp WHERE id = 1')->loadResult() != $new) throw new RuntimeException("$way, $name: old temporary data");
            if ($db->setQuery('SELECT COUNT(*) FROM #__flexicontent_cats_item_relations WHERE itemid = 2')->loadResult() != 1) throw new RuntimeException("$way, $name: another item was changed");
        }
    }
    // Joomla's batch copy sends the same event for an article without FLEXIcontent data
    $db->pdo->exec('DELETE FROM items_tmp WHERE id = 1; DELETE FROM cats_item_relations WHERE itemid = 1');
    $plugin->onContentAfterSave('com_content.article', (object) ['id' => 1, 'catid' => 6], false, []);
    if ($db->setQuery('SELECT COUNT(*) FROM #__flexicontent_cats_item_relations WHERE itemid = 1')->loadResult() != 0) throw new RuntimeException('Copied article');
    echo "Category change outside FLEXIcontent passed\n";
}
