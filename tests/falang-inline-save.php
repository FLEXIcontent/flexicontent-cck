<?php
/**
 * Inline FaLang translations saved with the item form (#629 and the follow-ups): runs the real
 * ParentClassItem::_saveJFdata() with its helpers, and the real FLEXIUtilities language list, against doubles of
 * Joomla's application, query object and database. The database double keeps the FaLang translation table in memory.
 * No Joomla, no database. Set FC_TEST_VERBOSE=1 to list every check.
 */
namespace Joomla\CMS {
    final class Factory {
        public static $app, $db;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($service) { return Factory::$db; } }; }
        public static function getDate() { return new class { public function format($format) { return '2026-12-16-10-00-00'; } }; }
    }
}
namespace Joomla\CMS\Application {
    final class ApplicationHelper {
        public static function stringURLSafe($string, $language = '') { return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($string)), '-'); }
    }
}
namespace Joomla\CMS\Language {
    final class Text {
        public static function _($key) { return $key === 'FLEXI_ALL' ? 'All' : $key; }
    }
}
namespace Joomla\String {
    /** Like Joomla's StringHelper, hands the value to PHP's string functions, which deprecate NULL */
    final class StringHelper {
        public static function strlen($string) { return mb_strlen($string); }
        public static function trim($string, $charlist = false) { return trim($string); }
    }
}
namespace {
    define('_JEXEC', 1);
    class_alias('Joomla\String\StringHelper', 'StringHelper');

    $checks = 0;
    $failures = array();
    $verbose = (bool) getenv('FC_TEST_VERBOSE');
    $check = function ($condition, $message, $detail = '') use (&$checks, &$failures, $verbose) {
        $checks++;
        if (!$condition) $failures[] = $message . ($detail !== '' ? ' [' . $detail . ']' : '');
        if ($verbose) echo ($condition ? 'PASS ' : 'FAIL ') . $message . "\n";
    };

    function source($path) {
        $text = @file_get_contents(__DIR__ . '/../' . $path);
        if ($text === false) throw new RuntimeException('Missing ' . $path);
        return $text;
    }

    /** The source of a method with its modifiers, up to its closing brace */
    function methodSource($source, $name) {
        if (!preg_match('/^[ \t]*((?:(?:public|protected|private|static|final)\s+)*function\s+&?\s*' . preg_quote($name, '/') . '\s*\()/m', $source, $match, PREG_OFFSET_CAPTURE)) return null;
        $method = ''; $depth = 0; $opened = false;
        foreach (token_get_all('<?php ' . substr($source, $match[1][1])) as $token) {
            if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
            $method .= is_array($token) ? $token[1] : $token;
            if ($token === '{' || (is_array($token) && in_array($token[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) { $depth++; $opened = true; }
            elseif ($token === '}' && --$depth === 0 && $opened) break;
        }
        return $method;
    }

    final class RawConnectionUsed extends RuntimeException {}

    /** Joomla's query object: the parts that the code under test uses */
    final class QueryDouble {
        private $type = 'SELECT', $table = '', $columns = array(), $sets = array(), $wheres = array();
        public function select($columns) { $this->columns = array_merge($this->columns, (array) $columns); return $this; }
        public function update($table) { $this->type = 'UPDATE'; $this->table = $table; return $this; }
        public function from($table) { $this->table = $table; return $this; }
        public function set($sets) { $this->sets = array_merge($this->sets, (array) $sets); return $this; }
        public function where($conditions) { $this->wheres = array_merge($this->wheres, (array) $conditions); return $this; }
        public function order($columns) { return $this; }
        public function __toString(): string {
            $where = $this->wheres ? ' WHERE ' . implode(' AND ', $this->wheres) : '';
            return $this->type === 'UPDATE'
                ? 'UPDATE ' . $this->table . ' SET ' . implode(', ', $this->sets) . $where
                : 'SELECT ' . implode(', ', $this->columns) . ' FROM ' . $this->table . $where;
        }
    }

    /** Joomla's database driver with the FaLang table (#__falang_content) in memory */
    final class FalangDbDouble {
        public static $languages = array(array(1, 'en-GB', 'English (en-GB)'), array(2, 'fr-FR', 'Français (France)'), array(3, 'en-US', 'English (United States)'));
        public $rows = array();          // "language_id|reference_field" => value
        public $deleted = array();       // one entry per DELETE: array(language id, fields or null for all fields)
        public $inserted = array();      // "language_id|reference_field", in insert order
        public $sourceUpdates = array(); // one entry per UPDATE #__content: column => value (null for NULL)
        public $nullQuoted = 0, $rawConnection = 0, $error = null;
        private $sql = '';

        public function quote($text, $escape = true) {
            if (is_array($text)) return array_map(array($this, 'quote'), $text);
            // Joomla's drivers escape (string) $text: a NULL date becomes '', which strict SQL modes refuse (#629)
            if ($text === null) $this->nullQuoted++;
            return "'" . addcslashes((string) $text, "\\'") . "'";
        }
        public function quoteName($name, $as = null) { return '`' . $name . '`'; }
        public function getQuery($new = false) { return new QueryDouble(); }
        public function setQuery($query, $offset = 0, $limit = 0) { $this->sql = (string) $query; return $this; }
        public function getConnection() { $this->rawConnection++; throw new RawConnectionUsed('the raw database connection was requested'); }
        public function loadObjectList($key = '') {
            if (strpos($this->sql, '#__languages') === false) throw new RuntimeException('Unexpected list query: ' . $this->sql);
            $languages = array();
            foreach (self::$languages as [$id, $code, $name]) {
                $languages[$id] = (object) array('id' => $id, 'image_prefix' => '', 'code' => $code, 'title_native' => $name, 'sef' => substr($code, 0, 2), 'name' => $name);
            }
            return $languages;
        }
        public function loadColumn() {
            if ($this->sql !== "SELECT language_id FROM #__falang_content WHERE reference_table = 'content' AND reference_id = 9 AND reference_field = 'alias'") {
                throw new RuntimeException('Unexpected alias query: ' . $this->sql);
            }
            $languages = array();
            foreach ($this->rows as $key => $value) {
                [$language, $field] = explode('|', $key);
                if ($field === 'alias') $languages[] = (int) $language;
            }
            return $languages;
        }
        public function loadResult() {
            // Has this translation an alias already?
            if (preg_match("/FROM #__falang_content WHERE language_id = (\d+) AND .*reference_field = '(\w+)'/s", $this->sql, $m)) return isset($this->rows[$m[1] . '|' . $m[2]]) ? 1 : 0;
            // getSafeUniqueAlias(): no other item has the alias
            if (strpos($this->sql, '#__flexicontent_items_tmp') !== false) return 0;
            throw new RuntimeException('Unexpected result query: ' . $this->sql);
        }
        public function execute() {
            $sql = $this->sql;
            $string = "'((?:[^'\\\\]|\\\\.)*)'";
            if (preg_match('/^\s*UPDATE #__content SET (.*) WHERE (.*)$/s', $sql, $m)) {
                if (!preg_match('/^`?id`? = 9\s*$/', $m[2])) throw new RuntimeException('Source UPDATE of another row: ' . $sql);
                preg_match_all("/`(\w+)` = (NULL|$string)/s", $m[1], $sets, PREG_SET_ORDER);
                $columns = array();
                foreach ($sets as $set) $columns[$set[1]] = $set[2] === 'NULL' ? null : stripslashes($set[3]);
                $this->sourceUpdates[] = $columns;
            } elseif (preg_match("/^DELETE FROM\s+#__falang_content\s+WHERE language_id = (\d+)\s+AND reference_table = 'content'\s+AND reference_id = 9(?:\s+AND reference_field IN \((.*)\))?\s*$/s", $sql, $m)) {
                $fields = null;
                if (isset($m[2])) { preg_match_all("/$string/", $m[2], $names); $fields = array_map('stripslashes', $names[1]); }
                $this->deleted[] = array((int) $m[1], $fields);
                foreach (array_keys($this->rows) as $key) {
                    [$language, $field] = explode('|', $key);
                    if ($language === $m[1] && ($fields === null || in_array($field, $fields, true))) unset($this->rows[$key]);
                }
            } elseif (preg_match("/^INSERT INTO #__falang_content\s*\([^)]*\)\s*VALUES\s*\(\s*(\d+),\s*9,\s*'content',\s*'(\w+)',\s*$string,/s", $sql, $m)) {
                $this->rows[$m[1] . '|' . $m[2]] = stripslashes($m[3]);
                $this->inserted[] = $m[1] . '|' . $m[2];
            } else {
                throw new RuntimeException('Unexpected statement: ' . $sql);
            }
            return true;
        }
    }

    final class AppDouble {
        private $dbtype;
        public function __construct($dbtype) { $this->dbtype = $dbtype; }
        public function get($name, $default = null) { return array('dbtype' => $this->dbtype, 'dbprefix' => 'jos_')[$name] ?? $default; }
        public function isClient($client) { return $client === 'administrator'; }
        public function enqueueMessage($message, $type = 'message') {}
    }

    // The real code: the model's save method with its helpers, and the language list
    $model = source('admin/models/parentclassitem.php');
    $methods = '';
    foreach (array('getFalangLanguages', '_saveJFdata', 'splitText', 'getSafeUniqueAlias') as $name) {
        $method = methodSource($model, $name);
        // getFalangLanguages() is optional: older code reads FLEXIUtilities::getLanguages() directly
        if ($method === null && $name !== 'getFalangLanguages') throw new RuntimeException('Missing ParentClassItem::' . $name . '()');
        $methods .= $method . "\n";
    }
    eval('final class FalangSaveModel { public $_db; public $records_dbtbl = \'content\'; ' . $methods . ' }');
    $helpers = source('site/classes/helpers/flexiutilities.php');
    eval('final class FLEXIUtilities { ' . methodSource($helpers, 'getlanguageslist') . "\n" . methodSource($helpers, 'getLanguages') . ' }');

    \Joomla\CMS\Factory::$app = new AppDouble('mysqli');
    \Joomla\CMS\Factory::$db = new FalangDbDouble();
    $cachedLanguages = serialize(FLEXIUtilities::getlanguageslist());

    $notices = array();
    $save = function ($case, array $jfdata, array $rows = array(), $dbtype = 'pdomysql') use (&$notices) {
        \Joomla\CMS\Factory::$app = new AppDouble($dbtype);
        $db = \Joomla\CMS\Factory::$db = new FalangDbDouble();
        $db->rows = $rows;
        $model = new FalangSaveModel();
        $model->_db = $db;
        $item = (object) array(
            'id' => 9, 'catid' => 2, 'language' => '*', 'title' => 'Source title', 'alias' => 'source-title',
            'introtext' => '<p>Source intro</p>', 'fulltext' => '<p>Source full</p>', 'images' => '{}', 'attribs' => '{"show_title":""}',
            'metadesc' => 'Source description', 'metakey' => 'source, keywords', 'publish_up' => '2026-12-01 00:00:00', 'publish_down' => null,
            'created' => '2026-12-01 00:00:00', 'created_by' => 7, 'modified' => '2026-12-16 09:00:00', 'modified_by' => 7,
        );
        set_error_handler(function ($severity, $message) use (&$notices, $case) {
            if (!(error_reporting() & $severity)) return false;
            $notices[] = $case . ': ' . $message;
            return true;
        });
        try {
            $model->_saveJFdata($jfdata, $item);
        } catch (Throwable $e) {
            $db->error = get_class($e) . ': ' . $e->getMessage();
        } finally {
            restore_error_handler();
        }
        return $db;
    };
    $same = function (array $a, array $b) { ksort($a); ksort($b); return $a === $b; };
    $show = function ($db) { return json_encode(array('error' => $db->error, 'rows' => $db->rows, 'deleted' => $db->deleted, 'inserted' => $db->inserted), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); };
    // A full language tab of the item form, and the same tab when the alias input is hidden (usealias_fe / usealias_be = 0)
    $form = function (array $values = array()) { return $values + array('title' => '', 'alias' => '', 'metadesc' => '', 'metakey' => '', 'text' => ''); };
    $noAlias = function (array $values = array()) { return $values + array('title' => '', 'metadesc' => '', 'metakey' => '', 'text' => ''); };

    // Exercise the table's source read and update as well as the translation writer.
    // A normal frontend read gets translated values. FaLang can also divert a table
    // update into the active translation when the object exposes getKeyName().
    $table = source('admin/tables/flexicontent_items.php');
    $readStart = strpos($table, '// Add the search tuple to the query.');
    $readStart = strpos($table, "\n\t\t}", $readStart) + 4;
    $readEnd = strpos($table, '// Check that we have a result.', $readStart);
    $read = substr($table, $readStart, $readEnd - $readStart);
    if (!preg_match('/^\t\tif \(\$this->\$k\)\R\t\t\{(.*?\$ret = \$this->_db->updateObject\(\$this->_tbl, \$record, \$k, \$updateNulls\);)/ms', $table, $part)) {
        throw new RuntimeException('Could not locate the article update in store()');
    }
    eval('final class ArticleTableFixture {
        public $_db, $_tbl = "#__content";
        public function read($loadSource) { $query = "article"; ' . $read . ' return $row; }
        public function write($record, $sourceFields) { $k = "id"; $updateNulls = true; ' . $part[1] . ' }
    }');
    $article = new ArticleTableFixture;
    $article->_db = new class {
        public $writes = [];
        public $source = ['alias'=>'original', 'metadesc'=>'English', 'images'=>'en.jpg', 'urls'=>'en'];
        public $translated = ['alias'=>'traduit', 'metadesc'=>'Francais', 'images'=>'fr.jpg', 'urls'=>'fr'];
        public function setQuery($query) { return $this; }
        public function loadAssoc() { return $this->translated; }
        public function loadAssocList($key = null, $column = null, $translate = true) {
            return [$translate ? $this->translated : $this->source];
        }
        public function updateObject($table, &$record, $key, $nulls) {
            if ($table === '#__content' && $key === 'id' && !method_exists($record, 'getKeyName')) {
                $this->writes[] = $nulls ? get_object_vars($record) : array_filter(get_object_vars($record), 'is_scalar');
            }
            return true;
        }
    };
    $check($article->read(false) === $article->_db->translated, 'normal item loads still use the active translation');
    $check($article->read(true) === $article->_db->source, 'inline frontend saves load untranslated alias, metadata and versioned media');
    $article->_db->source['images'] = 'replacement.jpg';
    $check($article->read(true)['images'] === 'replacement.jpg', 'the next save uses the current source image');
    $check(!preg_match('/\b(?:mysqli|mysql)_(?:query|error)\s*\(|->getConnection\s*\(/', methodSource($model, '_saveJFdata')),
        'source row: translation saving never asks for a raw connection');
    foreach (array('mysqli', 'mysql', 'pdomysql') as $dbtype) {
        $record = new class {
            public $id = 9, $title = 'Edited', $introtext = 'Intro', $fulltext = 'Rest', $publish_down = null;
            public function getKeyName() { return 'id'; }
        };
        $article->_db->writes = [];
        $article->write($record, array_keys(get_object_vars($record)));
        $db = $save("source row $dbtype", array('fr' => $form(array('title' => 'Titre'))), array(), $dbtype);
        $check($db->error === null && $db->rawConnection === 0, "source row ($dbtype): save completed through Joomla's driver", $show($db));
        $check($db->nullQuoted === 0, "source row ($dbtype): no NULL value was quoted");
        $check(count($article->_db->writes) === 1 && !$db->sourceUpdates, "source row ($dbtype): one source write with no diversion or second UPDATE");
        $check(($article->_db->writes[0] ?? null) === get_object_vars($record), "source row ($dbtype): saved source text and NULL finish date");
    }

    // Only the fields that the form posted are replaced: hidden inputs keep their stored translations
    $stored = array('2|title' => 'Ancien titre', '2|alias' => 'ancien-titre', '2|introtext' => '<p>Intro FR</p>', '2|metakey' => 'mots, clefs');
    $db = $save('title only', array('fr' => array('title' => 'Titre')), $stored);
    $check($db->error === null && $db->deleted === array(array(2, array('title'))) && $db->inserted === array('2|title'),
        'partial form: a title-only form deletes and inserts only the French title', $show($db));
    $check($same($db->rows, array('2|title' => 'Titre') + $stored), 'partial form: the alias, introduction and keywords that the form did not post are kept', $show($db));
    $db = $save('keywords cleared', array('fr' => array('metakey' => '')), $stored);
    $check($db->error === null && $db->deleted === array(array(2, array('metakey'))) && $db->inserted === array() && $same($db->rows, array_diff_key($stored, array('2|metakey' => 1))),
        'partial form: clearing the keywords removes only the keywords', $show($db));

    // The body: FaLang falls back to the source per column, so a translated body owns both of its halves
    $db = $save('read more', array('fr' => $form(array('title' => 'Titre', 'text' => '<p>Un</p><hr id="system-readmore" /><p>Deux</p>'))));
    $check(($db->rows['2|introtext'] ?? null) === '<p>Un</p>' && ($db->rows['2|fulltext'] ?? null) === '<p>Deux</p>', 'body: a translated Read More splits into the introduction and the full text', $show($db));
    $db = $save('single section', array('fr' => $form(array('title' => 'Titre', 'text' => '<p>Seul</p>'))));
    $check(($db->rows['2|introtext'] ?? null) === '<p>Seul</p>' && ($db->rows['2|fulltext'] ?? null) === '',
        'body: a translation without Read More stores an empty full text, so FaLang does not append the source full text', $show($db));
    $db = $save('break first', array('fr' => $form(array('title' => 'Titre', 'text' => '<hr id="system-readmore" /><p>Suite</p>'))));
    $check(($db->rows['2|introtext'] ?? null) === '' && ($db->rows['2|fulltext'] ?? null) === '<p>Suite</p>',
        'body: a translation that starts with the Read More break stores an empty introduction, so FaLang does not show the source introduction', $show($db));
    $db = $save('tab editors', array('fr' => $form(array('title' => 'Titre', 'text' => array('<p>Avant</p>', '<p>Onglet</p>')))));
    $check(($db->rows['2|introtext'] ?? null) === "<p>Avant</p>\n" && ($db->rows['2|fulltext'] ?? null) === '<p>Onglet</p>',
        'body: text split over tab editors keeps the part before the tabs as the introduction', $show($db));
    $db = $save('body cleared', array('fr' => $form(array('title' => 'Titre', 'alias' => 'titre'))), array('2|title' => 'Titre', '2|alias' => 'titre', '2|introtext' => '<p>Un</p>', '2|fulltext' => '<p>Deux</p>'));
    $check($db->error === null && $same($db->rows, array('2|title' => 'Titre', '2|alias' => 'titre')), 'body: clearing the translated body removes both halves', $show($db));

    // Untouched tabs: every language tab posts its empty inputs; nothing may be stored for them (no dated alias)
    $db = $save('untouched tabs', array('fr' => $form(), 'en-GB' => $form(), 'en-US' => $form(), 'en' => $form()));
    $check($db->error === null && $db->inserted === array() && $db->rows === array(), 'untouched tabs: empty tabs of languages without a translation store nothing', $show($db));
    $db = $save('title and alias cleared', array('fr' => $form()), array('2|title' => 'Titre', '2|alias' => 'titre'));
    $check($db->error === null && $db->rows === array(), 'alias: an empty title and alias clear the translated alias instead of storing a dated one', $show($db));
    $db = $save('empty alias input', array('fr' => $form(array('title' => 'Mon titre'))));
    $check(($db->rows['2|alias'] ?? null) === 'mon-titre', 'alias: an empty alias input is filled from the translated title', $show($db));

    // Hidden alias input (usealias_fe / usealias_be = 0): the form posts no alias at all
    $db = $save('hidden alias, new translation', array('fr' => $noAlias(array('title' => 'Mon titre', 'text' => '<p>Texte</p>'))));
    $check(($db->rows['2|alias'] ?? null) === 'mon-titre', 'hidden alias: a new translation gets an alias made from its translated title', $show($db));
    $db = $save('hidden alias, existing translation', array('fr' => $noAlias(array('title' => 'Nouveau titre'))), array('2|title' => 'Ancien titre', '2|alias' => 'ancien-titre'));
    $check(($db->rows['2|title'] ?? null) === 'Nouveau titre' && ($db->rows['2|alias'] ?? null) === 'ancien-titre', 'hidden alias: an existing translated alias is kept when the title changes', $show($db));

    // Regional languages: en-GB and en-US share the short code "en"; each has its own form key and its own rows
    $db = $save('regional', array('en-GB' => $form(array('title' => 'British title')), 'en-US' => $form(array('title' => 'American title')), 'fr' => $form(array('title' => 'Titre'))));
    $check(($db->rows['1|title'] ?? null) === 'British title' && ($db->rows['3|title'] ?? null) === 'American title', 'regional languages: jfdata[en-GB] and jfdata[en-US] are stored for their own language', $show($db));
    $check(($db->rows['2|title'] ?? null) === 'Titre', 'regional languages: a language with a unique short code keeps its jfdata[fr] key', $show($db));
    $db = $save('ambiguous key', array('en' => $form(array('title' => 'Which English?'))));
    $check($db->error === null && $db->rows === array(), 'regional languages: the ambiguous key jfdata[en] is stored for neither English', $show($db));

    // Languages that are no longer configured, and malformed requests
    $db = $save('removed language', array('de' => $form(array('title' => 'Titel')), 'de-DE' => $form(array('title' => 'Titel'))), array('99|title' => 'Removed language title', '2|title' => 'Titre'));
    $check($db->error === null && $db->deleted === array() && $db->inserted === array() && $same($db->rows, array('99|title' => 'Removed language title', '2|title' => 'Titre')),
        'removed language: posted data of a language that is not configured is skipped and stored rows are left alone', $show($db));
    $db = $save('malformed', array('fr' => 'Titre'));
    $check($db->error === null && $db->rows === array(), 'malformed request: a language entry that is not an array is skipped', $show($db));

    $check(serialize(FLEXIUtilities::getlanguageslist()) === $cachedLanguages, 'saving leaves the cached language list (shared with the form and the fields) unchanged');
    $check($notices === array(), 'no save logs a PHP notice, warning or deprecation', implode(' | ', array_unique($notices)));

    if ($failures) { fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL . count($failures) . ' of ' . $checks . " checks failed\n"); exit(1); }
    echo $checks . " inline FaLang save checks passed\n";
}
