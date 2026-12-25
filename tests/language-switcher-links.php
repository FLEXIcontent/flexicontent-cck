<?php
// The links of the language switcher: the address code of each language, and only translations that the visitor can open.
namespace Joomla\CMS {
    class Factory {
        public static $app, $db;
        static function getApplication() { return self::$app; }
        static function getContainer() { return self::$db; }
        static function getDate() { return new class { function toSql() { return '2026-06-01 00:00:00'; } }; }
    }
}
namespace Joomla\CMS\Language {
    class LanguageHelper {
        static function getLanguages($key) {
            return array_map(fn($sef) => (object) ['sef' => $sef],
                ['en-GB' => 'en', 'en-US' => 'en-us', 'zh-CN' => 'zh', 'zh-TW' => 'tw', 'de-DE' => 'de']);
        }
    }
}
namespace Joomla\Component\Categories\Administrator\Helper { abstract class CategoryAssociationHelper {} }
namespace {
    define('_JEXEC', 1);
    define('JVERSION', '6.0.0');
    define('FLEXI_J40GE', true);
    define('FLEXI_FALANG', false);
    define('JPATH_SITE', __DIR__ . '/missing');
    class FlexicontentHelperRoute {
        // The language of the record is in the address already, the switcher adds the last word
        static function getItemRoute($slug, $cat, $menu, $item) { return "item=$slug"; }
        static function getCategoryRoute($slug, $menu, $vars, $cat) { return "cat=$slug"; }
    }
    class flexicontent_html { static function getCatViewLayoutVars() { return []; } }
    require dirname(__DIR__) . '/site/classes/helpers/security.php';
    require dirname(__DIR__) . '/site/helpers/association.php';

    class Visitor {
        public $edit = false;
        function getAuthorisedViewLevels() { return [1]; }
        function authorise($action, $asset) { return $this->edit; }
    }
    class App {
        public $user, $input;
        function getIdentity() { return $this->user; }
    }
    class Input {
        public $values = [];
        function get($name, $default = null) { return $this->values[$name] ?? $default; }
        function getInt($name, $default = 0) { return (int) $this->get($name, $default); }
        function getCmd($name, $default = '') { return $this->get($name, $default); }
    }
    class Db {
        public $pdo, $sql;
        function get($service) { return $this; }
        function quote($text) { return $this->pdo->quote($text); }
        function getNullDate() { return '0000-00-00 00:00:00'; }
        function setQuery($sql) {
            $this->sql = preg_replace('/"([:\w.]+)"/', "'$1'", str_replace('#__', '', $sql));
            return $this;
        }
        function loadObject() { return $this->pdo->query($this->sql)->fetchObject(); }
        function loadObjectList($key = null) {
            $rows = [];
            foreach ($this->pdo->query($this->sql)->fetchAll(PDO::FETCH_OBJ) as $row) $key ? $rows[$row->$key] = $row : $rows[] = $row;
            return $rows;
        }
    }
    $db = \Joomla\CMS\Factory::$db = new Db;
    $app = \Joomla\CMS\Factory::$app = new App;
    $app->user = new Visitor;
    $app->input = new Input;
    $db->pdo = class_exists('Pdo\Sqlite')
        ? new \Pdo\Sqlite('sqlite::memory:')
        : new \PDO('sqlite::memory:');
    $db->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $register = method_exists($db->pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
    $db->pdo->$register('CONCAT_WS', fn($glue, ...$parts) => implode($glue, $parts));
    $db->pdo->$register('CHAR_LENGTH', fn($text) => mb_strlen((string) $text));
    $db->pdo->exec("CREATE TABLE associations (id, context, `key`);
        CREATE TABLE content (id, alias, language, catid, state, access, publish_up, publish_down);
        CREATE TABLE flexicontent_items_ext (item_id, type_id);
        CREATE TABLE flexicontent_types (id, published, access);
        CREATE TABLE categories (id, alias, language, extension, lft, rgt, published, access);
        INSERT INTO flexicontent_types VALUES (1, 1, 1), (2, 1, 3);
        INSERT INTO categories VALUES (5, 'open', '*', 'com_content', 1, 2, 1, 1), (6, 'closed', '*', 'com_content', 3, 6, 0, 1),
            (7, 'inside-closed', '*', 'com_content', 4, 5, 1, 1), (11, 'c-gb', 'en-GB', 'com_content', 7, 8, 1, 1),
            (12, 'c-us', 'en-US', 'com_content', 9, 10, 1, 1), (13, 'c-tw', 'zh-TW', 'com_content', 11, 12, 1, 1),
            (14, 'c-de', 'de-DE', 'com_content', 13, 14, 1, 1);
        INSERT INTO associations VALUES (11, 'com_categories.item', 'c'), (12, 'com_categories.item', 'c'),
            (13, 'com_categories.item', 'c'), (14, 'com_categories.item', 'c')");
    $n = 0;
    foreach (['en-GB', 'en-US', 'zh-CN', 'zh-TW', 'de-DE'] as $language) {
        $n++;
        $db->pdo->exec("INSERT INTO content VALUES ($n, 'a$n', '$language', 5, 1, 1, NULL, NULL);
            INSERT INTO flexicontent_items_ext VALUES ($n, 1); INSERT INTO associations VALUES ($n, 'com_content.item', 'i')");
    }
    function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }
    function code($link) { return substr($link, strrpos($link, '&lang=') + 6); }

    // Address code
    $links = FlexicontentHelperAssociation::getAssociations(1, 'item');
    check(array_map('code', $links) == ['en-GB' => 'en', 'en-US' => 'en-us', 'zh-CN' => 'zh', 'zh-TW' => 'tw', 'de-DE' => 'de'],
        'Wrong address code of a language: ' . json_encode($links));

    // Which translations of the item
    $cases = [
        'draft' => ['state = 0', false], 'trashed' => ['state = -2', false], 'waiting for approval' => ['state = -3', false],
        'in progress' => ['state = -5', true], 'archived' => ['state = 2', true],
        'not started' => ["publish_up = '2027-01-01 00:00:00'", false], 'started' => ["publish_up = '2026-01-01 00:00:00'", true],
        'expired' => ["publish_down = '2026-01-01 00:00:00'", false], 'zero dates' => ["publish_up = '0000-00-00 00:00:00', publish_down = '0000-00-00 00:00:00'", true],
        'other view level' => ['access = 3', false, false], 'closed category' => ['catid = 6', false, false], 'closed parent category' => ['catid = 7', false, false],
    ];
    foreach ($cases as $name => $case) {
        $db->pdo->exec('UPDATE content SET ' . $case[0] . ' WHERE id = 5');
        foreach ([false, true] as $editor) {
            $app->user->edit = $editor;
            $expected = $editor ? $case[2] ?? true : $case[1];
            $links = FlexicontentHelperAssociation::getItemAssociations(1);
            check(isset($links['de-DE']) === $expected && count($links) === 4 + (int) $expected, "Translation \"$name\", " . ($editor ? 'editor' : 'visitor'));
            check(isset(FlexicontentHelperAssociation::getItemAssociations(5)['de-DE']), "The open item itself is left out: $name");
        }
        $app->user->edit = false;
        $db->pdo->exec('UPDATE content SET state = 1, access = 1, catid = 5, publish_up = NULL, publish_down = NULL WHERE id = 5');
    }
    $db->pdo->exec('UPDATE flexicontent_items_ext SET type_id = 2 WHERE item_id = 5');
    check(!isset(FlexicontentHelperAssociation::getItemAssociations(1)['de-DE']), 'Translation of a type that the visitor may not view');

    // Categories
    $app->input->values = ['view' => 'category', 'cid' => 11];
    check(count(FlexicontentHelperAssociation::getAssociations(0, 'category')) === 4, 'A public category is missing');
    foreach (['published = 0', 'access = 3'] as $change) {
        $db->pdo->exec("UPDATE categories SET $change WHERE id = 14");
        flexicontent_security::forgetArticleCategories();
        check(array_keys(FlexicontentHelperAssociation::getCatAssociations(11)) === ['en-GB', 'en-US', 'zh-TW'], "Category with $change is offered");
        $db->pdo->exec('UPDATE categories SET published = 1, access = 1 WHERE id = 14');
    }
    // A category for all languages: the code switches the language of its list
    $db->pdo->exec("UPDATE categories SET language = '*' WHERE id = 11");
    flexicontent_security::forgetArticleCategories();
    $links = FlexicontentHelperAssociation::getAssociations(0, 'category');
    check(code($links['en-US']) === 'en-us' && code($links['zh-TW']) === 'tw', 'Wrong address code in a category link: ' . json_encode($links));
    echo "Language switcher links passed\n";
}
