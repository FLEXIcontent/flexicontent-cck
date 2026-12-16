<?php
/**
 * Inline FaLang translations in the item form: runs the real FaLang block that ParentClassItem::getItem() loads
 * through _loadRecord(), the language tab conditions of admin/views/item/tmpl/common/render_fields.php and the
 * description editors of FlexicontentFields, with the real FLEXIUtilities language list, against doubles.
 * No Joomla, no database.
 * Set FC_TEST_VERBOSE=1 to list every check.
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
    define('FLEXI_FISH', true);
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

    /** The part of $text from $from up to (not including) $to */
    function between($text, $from, $to, $what) {
        $start = strpos($text, $from);
        $end = $start === false ? false : strpos($text, $to, $start);
        if ($end === false) throw new RuntimeException('Missing ' . $what);
        return substr($text, $start, $end - $start);
    }

    final class QueryDouble {
        public function __call($name, $arguments) { return $this; }
        public function __toString(): string { return 'SELECT FROM #__languages'; }
    }

    /** The language table, and the FaLang rows (#__falang_content) of item 9 */
    final class FormDbDouble {
        public $falang = array();
        private $sql = '';
        public function quote($text, $escape = true) { return "'" . addcslashes((string) $text, "\\'") . "'"; }
        public function getQuery($new = false) { return new QueryDouble(); }
        public function setQuery($query) { $this->sql = (string) $query; return $this; }
        public function loadObjectList($key = '') {
            if (strpos($this->sql, '#__languages') !== false) {
                $languages = array();
                foreach (array(array(1, 'en-GB', 'English (en-GB)'), array(2, 'fr-FR', 'Français (France)'), array(3, 'en-US', 'English (United States)')) as [$id, $code, $name]) {
                    $languages[$id] = (object) array('id' => $id, 'image_prefix' => '', 'code' => $code, 'title_native' => $name, 'sef' => substr($code, 0, 2), 'name' => $name);
                }
                return $languages;
            }
            if (preg_match("/FROM #__falang_content AS jfc\s+WHERE jfc.reference_table = 'content' AND jfc.reference_id = 9\s*$/", $this->sql)) {
                $rows = array();
                foreach ($this->falang as [$language, $field, $value]) $rows[] = (object) array('language_id' => $language, 'reference_field' => $field, 'value' => $value, 'published' => 1);
                return $rows;
            }
            throw new RuntimeException('Unexpected query: ' . $this->sql);
        }
    }

    final class AppDouble {
        public function isClient($client) { return $client === 'administrator'; }
        public function enqueueMessage($message, $type = 'message') {}
    }

    // The real code: the FaLang block of _loadRecord() (with the model's language helper, if any) and the language list
    $model = source('admin/models/parentclassitem.php');
    $block = between(methodSource($model, '_loadRecord'), "\$nn_content_tbl = 'falang_content';", '//echo "<pre>"; print_r($item->item_translations); exit;', 'the FaLang block of _loadRecord()');
    eval('final class FalangFormModel { public $records_dbtbl = \'content\'; ' . methodSource($model, 'getFalangLanguages') . "\n"
        . 'public function loadTranslations($item, $db, $app, $pk, $editjf_translations, $task, $option) { ' . $block . "\n" . ' return $item; } }');
    $helpers = source('site/classes/helpers/flexiutilities.php');
    eval('final class FLEXIUtilities { ' . methodSource($helpers, 'getlanguageslist') . "\n" . methodSource($helpers, 'getLanguages') . ' }');

    \Joomla\CMS\Factory::$app = new AppDouble();
    \Joomla\CMS\Factory::$db = new FormDbDouble();
    $cachedLanguages = serialize(FLEXIUtilities::getlanguageslist());

    $notices = array();
    $load = function ($case, $language, array $falang = array()) use (&$notices) {
        $db = \Joomla\CMS\Factory::$db = new FormDbDouble();
        $db->falang = $falang;
        $item = (object) array('id' => 9, 'language' => $language);
        $error = null;
        set_error_handler(function ($severity, $message) use (&$notices, $case) {
            if (!(error_reporting() & $severity)) return false;
            $notices[] = $case . ': ' . $message;
            return true;
        });
        try {
            (new FalangFormModel())->loadTranslations($item, $db, \Joomla\CMS\Factory::$app, 9, 2, 'edit', 'com_flexicontent');
        } catch (Throwable $e) {
            $error = get_class($e) . ': ' . $e->getMessage();
        } finally {
            restore_error_handler();
        }
        return array($item, $error);
    };
    $describe = function ($item) {
        $out = array();
        foreach ((array) ($item->item_translations ?? array()) as $id => $t) {
            $out[$id] = array('code' => $t->code, 'key' => $t->shortcode, 'label' => $t->name, 'title' => $t->fields->title->value ?? null, 'text' => $t->fields->text->value ?? null);
        }
        return json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    };

    // getItem(): an item in en-GB with a French translation, and an American one that has only a full text
    [$item, $error] = $load('getItem', 'en-GB', array(
        array(2, 'title', 'Titre'), array(2, 'introtext', '<p>Intro FR</p>'), array(2, 'fulltext', '<p>Suite FR</p>'),
        array(3, 'fulltext', '<p>US full</p>'),
    ));
    $t = (array) ($item->item_translations ?? array());
    $check($error === null && array_keys($t) === array(1, 2, 3), 'getItem: every configured language gets a translation object (the All entry only for items in All)', ($error ?? '') . ' ' . $describe($item));
    $check(isset($t[2]) && ($t[2]->fields->title->value ?? null) === 'Titre' && ($t[2]->fields->text->value ?? null) === '<p>Intro FR</p><hr id="system-readmore" /><p>Suite FR</p>',
        'getItem: the French title, and the introduction and full text joined by the Read More break, are loaded', $describe($item));
    $check(isset($t[3]) && ($t[3]->fields->text->value ?? null) === '<hr id="system-readmore" /><p>US full</p>', 'getItem: a translation with only a full text gets an editor text that starts with the Read More break', $describe($item));
    $check(isset($t[1]) && ($t[1]->fields->text->value ?? false) === '', 'getItem: a language without FaLang rows gets an empty string as editor text, not NULL', $describe($item));
    $check(isset($t[1], $t[3]) && $t[1]->shortcode === 'en-GB' && $t[3]->shortcode === 'en-US' && $t[1]->name === 'English [en-GB]' && $t[3]->name === 'English [en-US]',
        'getItem: en-GB and en-US get their own form keys and the labels "English [en-GB]" and "English [en-US]"', $describe($item));
    $check(isset($t[2]) && $t[2]->shortcode === 'fr' && $t[2]->name === 'Français', 'getItem: a language with a unique short code keeps its key (fr) and a one-word label', $describe($item));

    // A content language can be removed in Joomla while FaLang keeps its translations
    [$item, $error] = $load('getItem, removed language', 'en-GB', array(array(2, 'title', 'Titre'), array(99, 'title', 'Removed language title')));
    $check($error === null && isset($item->item_translations) && !isset($item->item_translations->{99}) && ($item->item_translations->{2}->fields->title->value ?? null) === 'Titre',
        'getItem: FaLang rows of a language that is no longer configured are skipped', ($error ?? '') . ' ' . $describe($item));

    // The language tabs of the item form: title, alias, meta description, meta keywords and the fields tab sets
    $template = source('admin/views/item/tmpl/common/render_fields.php');
    preg_match_all('/<\?php foreach \(\$this->row->item_translations as \$t\): \?>\s*<\?php if \((.*?)\) : \?>/', $template, $conditions);
    $check(count($conditions[1]) === 5, 'form tabs: the five language tab sets are found in render_fields.php', count($conditions[1]) . ' found');
    $methods = '';
    foreach ($conditions[1] as $i => $condition) $methods .= 'public function shows' . $i . '($t, $disable_langs) { return ' . $condition . '; } ';
    eval('final class FalangTabsProbe { public $row, $itemlang; ' . $methods . ' }');

    // The description editors of the same tabs (FlexicontentFields::getFieldDisplay(), maintext)
    $fields = source('site/classes/flexicontent.fields.php');
    $editorLoop = between(between($fields, "case 'maintext':", 'break;', 'the maintext case'), 'if (isset($item->item_translations))', "FLEXIUtilities::call_FC_Field_Func('textarea', 'onDisplayField'", 'the maintext translation editors');
    eval('function falangDescriptionEditors($item) { $field = new stdClass(); $editors = array(); ' . $editorLoop . ' $editors[] = $field->name[1]; } } return $editors; }');

    $tabCases = array(
        // item language, disabled languages, shown tab languages, their jfdata keys
        array('en-GB', array(), array('fr-FR', 'en-US'), array('fr', 'en-US')),
        array('fr-FR', array(), array('en-GB', 'en-US'), array('en-GB', 'en-US')),
        array('*', array(), array('en-GB', 'fr-FR', 'en-US'), array('en-GB', 'fr', 'en-US')),
        array('en-GB', array('fr-FR'), array('en-US'), array('en-US')),
    );
    foreach ($tabCases as [$language, $disabled, $codes, $keys]) {
        [$item] = $load('tabs ' . $language, $language);
        $probe = new FalangTabsProbe();
        $probe->row = $item;
        $probe->itemlang = (object) array('shortcode' => substr($item->language, 0, 2)); // as admin/views/item/view.html.php
        $shownCodes = $shownKeys = array();
        foreach (array_keys($conditions[1]) as $i) {
            $c = $k = array();
            foreach ((array) ($item->item_translations ?? array()) as $t) {
                if ($probe->{'shows' . $i}($t, $disabled)) { $c[] = $t->code; $k[] = $t->shortcode; }
            }
            $shownCodes[] = $c; $shownKeys[] = $k;
        }
        $label = 'form tabs (' . $language . ' item' . ($disabled ? ', ' . implode(',', $disabled) . ' disabled' : '') . ')';
        $check(count($shownCodes) === 5 && count(array_unique(array_map('json_encode', $shownCodes))) === 1 && $shownCodes[0] === $codes,
            $label . ': every tab set shows ' . implode(', ', $codes) . ', by the full language code', json_encode($shownCodes));
        $check(count($shownKeys) === 5 && $shownKeys[0] === $keys && count(array_unique($shownKeys[0])) === count($shownKeys[0]),
            $label . ': the tabs post under distinct keys jfdata[' . implode('], jfdata[', $keys) . ']', json_encode($shownKeys[0] ?? null));
        if (!$disabled) {
            $editors = falangDescriptionEditors($item);
            $check($editors === $keys, $label . ': one description editor is built for each tab, under the same key', json_encode($editors));
        }
    }

    $check(serialize(FLEXIUtilities::getlanguageslist()) === $cachedLanguages, 'getItem: the cached language list (shared with the item view and the fields) is not modified');
    $check($notices === array(), 'getItem: building the translations logs no PHP notice, warning or deprecation', implode(' | ', array_unique($notices)));

    if ($failures) { fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL . count($failures) . ' of ' . $checks . " checks failed\n"); exit(1); }
    echo $checks . " inline FaLang form checks passed\n";
}
