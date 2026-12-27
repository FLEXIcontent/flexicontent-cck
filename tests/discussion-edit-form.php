<?php
/**
 * The edit form of the comments manager: saving the translations posted by the form, and the HTML of the form.
 * Runs the real translations helper and form template with doubles of Joomla and of the database, no bootstrap.
 *
 *   php tests/discussion-edit-form.php
 */
namespace Joomla\CMS {
    final class Factory {
        public static $app, $db;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($service) { return Factory::$db; } }; }
        public static function getDate($when = 'now') { return new class { public function toSql() { return '2026-12-08 10:00:00'; } }; }
    }
}
namespace Joomla\CMS\Language {
    final class Text {
        public static function _($key) { return $key; }
        public static function sprintf($key, ...$args) { return $key . '(' . implode(',', $args) . ')'; }
    }
    final class LanguageHelper {
        public static function getContentLanguages($a, $b, $c) {
            return array(
                'en-GB' => (object) array('title' => 'English', 'sef' => 'en', 'published' => 1),
                'ru-RU' => (object) array('title' => 'Russian', 'sef' => 'ru', 'published' => 1),
                'uk-UA' => (object) array('title' => 'Ukrainian', 'sef' => 'uk', 'published' => 1),
            );
        }
    }
}
namespace Joomla\CMS\Toolbar {
    final class Toolbar { public static function getInstance($n) { return new self; } public function render() { return '<toolbar/>'; } }
}
namespace Joomla\CMS\HTML {
    final class HTMLHelper { public static function _($key, ...$args) { return $key === 'form.token' ? '<input type="hidden" name="tok123" value="1" />' : ''; } }
}
namespace Joomla\Database {
    interface DatabaseInterface {}
}
namespace {
    use Joomla\CMS\Factory;

    define('_JEXEC', 1);
    define('JPATH_ROOT', dirname(__DIR__));

    $checks = 0; $failures = array();
    function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }
    function has($html, $needle, $label) { check(strpos($html, $needle) !== false, $label . ' (missing: ' . $needle . ')'); }
    function hasNot($html, $needle, $label) { check(strpos($html, $needle) === false, $label . ' (found: ' . $needle . ')'); }

    // Query builder double: the query is a string
    final class QueryDouble {
        public $parts = array();
        public function __call($name, $args) { $this->parts[] = $name . ':' . implode(' ', array_map('strval', $args)); return $this; }
        public function __toString() { return implode("\n", $this->parts); }
    }

    // Database double: the table of the translations, in memory
    final class DbDouble {
        public $rows = array(), $query = '', $writes = 0;
        public function getQuery($new = false) { return new QueryDouble; }
        public function quote($v) { return "'" . addslashes((string) $v) . "'"; }
        public function setQuery($q) { $this->query = (string) $q; return $this; }
        public function loadObjectList() {
            preg_match('/comment_id IN \(([\d,]+)\)/', $this->query, $m);
            $ids = $m ? array_map('intval', explode(',', $m[1])) : array();
            return array_values(array_filter($this->rows, function ($r) use ($ids) { return in_array((int) $r->comment_id, $ids, true); }));
        }
        public function execute() {
            if (strpos($this->query, 'delete:') === 0 && preg_match("/comment_id = (\d+)\nwhere:language = '([^']+)'/", $this->query, $m)) {
                unset($this->rows[$m[1] . ':' . $m[2]]);
            }
            return true;
        }
        public function insertObject($table, $row) { $this->rows[$row->comment_id . ':' . $row->language] = clone $row; $this->writes++; return true; }
    }
    final class AppDouble {
        public function getIdentity() { return (object) array('id' => 9); }
    }

    class flexicontent_html {
        public static function dataFilter($v, $max, $type, $x) { $v = strip_tags((string) $v); return $max ? mb_substr($v, 0, $max) : $v; }
    }

    // The engines that the form template names
    class FlexicontentTranslator { public static function getLabel($engine) { return strtoupper($engine); } }

    require JPATH_ROOT . '/admin/helpers/discussion/translations.php';

    Factory::$db  = $db = new DbDouble;
    Factory::$app = new AppDouble;

    $T = 'FlexicontentCommentTranslations';

    // A stored translation, made for an original text
    $translation = function ($comment_id, $tag, $text, $original, $engine = '') use ($db, $T) {
        $db->rows[$comment_id . ':' . $tag] = (object) array('comment_id' => $comment_id, 'language' => $tag, 'text' => $text,
            'original_hash' => $T::hash($original), 'engine' => $engine, 'modified' => '', 'modified_by' => 0);
    };
    $stored = function ($comment_id, $tag) use ($db) { return $db->rows[$comment_id . ':' . $tag] ?? null; };


    /**
     * Saving the translations of the form
     */

    $comment = (object) array('id' => 1, 'text' => 'Hello world', 'language' => 'en-GB');

    // A new manual translation
    $T::save($comment, array('ru-RU' => array('text' => 'Привет, мир', 'engine' => '', 'uptodate' => '', 'loaded' => $T::hash(''))));
    check($stored(1, 'ru-RU') && $stored(1, 'ru-RU')->text === 'Привет, мир', 'new manual translation is stored');
    check($stored(1, 'ru-RU')->engine === '', 'a manual translation has no engine');
    check($T::status($comment, $stored(1, 'ru-RU')) === 'ok', 'a new translation is up to date');

    // The form posts an unchanged translation: nothing is written
    $db->writes = 0;
    $T::save($comment, array('ru-RU' => array('text' => 'Привет, мир', 'engine' => '', 'uptodate' => '', 'loaded' => $T::hash('Привет, мир'))));
    check($db->writes === 0, 'an unchanged translation is not written again');

    // An outdated machine translation, unchanged in the form: it stays outdated (not marked up to date by saving the form)
    $translation(2, 'ru-RU', 'Старый перевод', 'Old text', 'deepl');
    $comment2 = (object) array('id' => 2, 'text' => 'New text', 'language' => 'en-GB');
    $T::save($comment2, array('ru-RU' => array('text' => 'Старый перевод', 'engine' => '', 'uptodate' => '', 'loaded' => $T::hash('Старый перевод'))));
    check($T::status($comment2, $stored(2, 'ru-RU')) === 'outdated', 'an unchanged outdated translation stays outdated');

    // Confirmed in the form: up to date, the engine is kept
    $T::save($comment2, array('ru-RU' => array('text' => 'Старый перевод', 'engine' => '', 'uptodate' => '1', 'loaded' => $T::hash('Старый перевод'))));
    check($T::status($comment2, $stored(2, 'ru-RU')) === 'ok', 'a confirmed translation is up to date');
    check($stored(2, 'ru-RU')->engine === 'deepl', 'a confirmed machine translation keeps its engine');

    // Edited by hand: a manual translation
    $T::save($comment2, array('ru-RU' => array('text' => 'Новый текст', 'engine' => '', 'uptodate' => '', 'loaded' => $T::hash('Старый перевод'))));
    check($stored(2, 'ru-RU')->text === 'Новый текст' && $stored(2, 'ru-RU')->engine === '', 'an edited translation becomes manual');

    // Machine translation made in the form
    $T::save($comment2, array('uk-UA' => array('text' => 'Новий текст', 'engine' => 'openai', 'uptodate' => '1', 'loaded' => $T::hash(''))));
    check($stored(2, 'uk-UA') && $stored(2, 'uk-UA')->engine === 'openai', 'a machine translation of the form keeps its engine');
    check($T::status($comment2, $stored(2, 'uk-UA')) === 'ok', 'a machine translation of the form is up to date');

    // A forged engine name is not stored
    $T::save($comment2, array('uk-UA' => array('text' => 'Інший текст', 'engine' => 'bad engine!', 'uptodate' => '1', 'loaded' => $T::hash('Новий текст'))));
    check($stored(2, 'uk-UA')->engine === '', 'an invalid engine name is dropped');

    // Cleared text: the translation is deleted
    $T::save($comment2, array('uk-UA' => array('text' => '   ', 'engine' => '', 'uptodate' => '', 'loaded' => $T::hash('Інший текст'))));
    check($stored(2, 'uk-UA') === null, 'a cleared translation is deleted');

    // The language of the original (or a variant of it) and unknown languages are skipped
    $db->writes = 0;
    $T::save($comment2, array(
        'en-GB' => array('text' => 'Not a translation', 'loaded' => $T::hash('')),
        'en-US' => array('text' => 'Not a translation', 'loaded' => $T::hash('')),
        'de-DE' => array('text' => 'Unbekannt', 'loaded' => $T::hash('')),
        'xx'    => 'not an array',
    ));
    check($db->writes === 0, 'original language, its variants and unknown languages are skipped');

    // HTML in a translation is plain text, it is stored as it was written and escaped when it is displayed
    $T::save($comment2, array('ru-RU' => array('text' => '<b>Жирный</b> текст', 'loaded' => $T::hash('Новый текст'))));
    check($stored(2, 'ru-RU')->text === '<b>Жирный</b> текст', 'HTML in a translation is kept as text');

    // Nothing posted, or a comment without id
    $db->writes = 0;
    $T::save($comment2, null);
    $T::save((object) array('id' => 0, 'text' => 'x', 'language' => 'en-GB'), array('ru-RU' => array('text' => 'y')));
    check($db->writes === 0, 'nothing is saved without posted translations or without a comment id');


    /**
     * The HTML of the form
     */

    final class FieldDouble {
        public $fieldname, $hidden, $label, $input, $attrs;
        public function __construct($name, $hidden = false) {
            $this->fieldname = $name; $this->hidden = $hidden;
            $this->label = '<label>' . strtoupper($name) . '</label>';
            $this->input = '<input name="jform[' . $name . ']" type="' . ($hidden ? 'hidden' : 'text') . '" />';
            $this->attrs = array('label' => 'LBL_' . strtoupper($name));
        }
        public function getAttribute($name, $default = null) { return $this->attrs[$name] ?? $default; }
    }
    final class FormDouble {
        public $fields;
        public function getFieldsets() { return array('basic' => (object) array()); }
        public function getFieldset($name) { return $this->fields; }
    }
    final class InputDouble { public function getCmd($n) { return ''; } }
    final class FormAppDouble { public $input; public function __construct() { $this->input = new InputDouble; } }
    #[\AllowDynamicProperties]
    final class ViewDouble {}

    // Render the template as the view would (the template reads $this)
    $render = function ($view) {
        $prev = Factory::$app;
        Factory::$app = new FormAppDouble;
        ob_start();
        (function () { include JPATH_ROOT . '/admin/views/discussion/tmpl/default.php'; })->call($view);
        Factory::$app = $prev;
        return ob_get_clean();
    };

    $names  = array('content_id', 'field_id', 'parent_id', 'user_id', 'name', 'email', 'text', 'language', 'state', 'approved', 'is_official', 'id');
    $hidden = array('parent_id', 'id');

    $view = new ViewDouble;
    $view->form = new FormDouble;
    $view->form->fields = array_map(function ($n) use ($hidden) { return new FieldDouble($n, in_array($n, $hidden, true)); }, $names);
    $view->_tmpl = '';
    $view->commented_item = (object) array('id' => 42, 'title' => 'Phone <X>', 'language' => 'en-GB',
        'edit_url' => 'index.php?option=com_flexicontent&task=items.edit&view=item&id=42', 'site_url' => '/phone#fcdc-c-5');
    $view->dc_field = (object) array('id' => 7, 'title' => 'Comments', 'mode' => 'FLEXI_DC_CFG_MODE_COMMENTS');
    $view->parent_comment = (object) array('id' => 4, 'found' => true, 'author' => 'Anna', 'text' => 'The first comment',
        'edit_url' => 'index.php?option=com_flexicontent&task=discussions.edit&view=discussion&id=4');
    $view->author = (object) array('id' => 0, 'found' => false, 'name' => '', 'username' => '', 'edit_url' => '');
    $view->translation_languages = array('ru-RU' => (object) array('title' => 'Russian', 'sef' => 'ru'));
    $view->translations = array('ru-RU' => (object) array('status' => 'outdated', 'text' => 'Старый <перевод>', 'engine' => 'deepl', 'loaded' => 'abc'));

    $html = $render($view);

    has($html, 'Phone &lt;X&gt;', 'the item title is shown, escaped');
    has($html, 'href="index.php?option=com_flexicontent&amp;task=items.edit&amp;view=item&amp;id=42"', 'the item can be edited in a new tab');
    has($html, 'href="/phone#fcdc-c-5"', 'the comment can be viewed on the site');
    has($html, 'ID 7, FLEXI_DC_CFG_MODE_COMMENTS', 'the field and its mode are shown');
    has($html, 'LBL_PARENT_ID', 'the reply-to row has a label');
    has($html, 'The first comment', 'the replied comment is quoted');
    has($html, 'task=discussions.edit&amp;view=discussion&amp;id=4"', 'the replied comment can be edited');
    hasNot($html, 'target="_blank" href="index.php?option=com_flexicontent&amp;task=discussions.edit', 'the replied comment opens in the same tab');
    has($html, 'FLEXI_GUEST', 'a guest author is named so');
    has($html, 'name="jform[name]"', 'a guest comment has an editable name');
    has($html, 'name="jform[email]"', 'a guest comment has an editable email');
    has($html, 'name="comment_translations[ru-RU][text]"', 'the translation has a text area');
    has($html, 'Старый &lt;перевод&gt;</textarea>', 'the translation text is escaped');
    has($html, 'name="comment_translations[ru-RU][uptodate]" value="1"', 'an outdated translation can be confirmed');
    has($html, 'name="comment_translations[ru-RU][loaded]" value="abc"', 'the loaded signature is posted');
    has($html, 'id="translation-ru-RU"', 'the translation block can be opened by the link of the list');
    has($html, 'fcTranslate.form()', 'the form can translate the text');
    has($html, 'FLEXI_REVIEW_TRANSLATION_MACHINE(DEEPL)', 'the engine of a machine translation is shown');
    has($html, 'name="controller" value="discussions"', 'the form posts to the comments controller');
    has($html, 'name="view" value="discussion"', 'the form posts its view');

    // The author is a user: name and email are those of the account, they are not in the form
    $view->author = (object) array('id' => 12, 'found' => true, 'name' => 'Ivan', 'username' => 'ivan',
        'edit_url' => 'index.php?option=com_users&task=user.edit&id=12');
    $view->translation_languages = array();
    $html = $render($view);

    has($html, 'Ivan', 'the user is named');
    has($html, 'ID 12, ivan', 'the user account is shown');
    has($html, 'index.php?option=com_users&amp;task=user.edit&amp;id=12', 'the user can be edited');
    hasNot($html, 'name="jform[name]"', 'the name of a user is not editable');
    hasNot($html, 'name="jform[email]"', 'the email of a user is not editable');
    hasNot($html, 'comment_translations', 'a field without multilingual comments has no translations');
    hasNot($html, 'fc-review-columns', 'without translations the form has one column');

    // A new comment: the item, the field and the author are chosen in the form
    $view->commented_item = $view->dc_field = $view->parent_comment = $view->author = null;
    $html = $render($view);

    has($html, 'name="jform[content_id]" type="text"', 'a new comment has the item selector');
    has($html, 'name="jform[field_id]" type="text"', 'a new comment has the field selector');
    hasNot($html, 'LBL_PARENT_ID', 'a new comment is not a reply');
    has($html, 'name="jform[name]"', 'a new comment can be written by a guest');

    // A new reply: the item, the field and the replied comment are shown, the author is chosen
    $view->commented_item = (object) array('id' => 42, 'title' => 'Phone', 'language' => 'en-GB', 'edit_url' => '', 'site_url' => '/phone#fcdc-c-4');
    $view->dc_field = (object) array('id' => 7, 'title' => 'Questions', 'mode' => 'FLEXI_DC_CFG_MODE_QUESTIONS');
    $view->parent_comment = (object) array('id' => 4, 'found' => true, 'approved' => false, 'author' => 'Anna', 'text' => 'Is it waterproof?',
        'edit_url' => 'index.php?option=com_flexicontent&task=discussions.edit&view=discussion&id=4');
    $view->reply_to = 4;
    $html = $render($view);

    has($html, 'Is it waterproof?', 'a reply quotes the replied question');
    has($html, 'href="/phone#fcdc-c-4"', 'the replied question can be viewed on the site');
    has($html, 'FLEXI_DC_FORM_PARENT_PENDING', 'a reply to a question waiting for approval tells that it approves it');
    has($html, 'name="jform[parent_id]"', 'a reply posts the replied comment');
    has($html, 'name="jform[user_id]"', 'the author of a reply is chosen');

    $view->parent_comment->approved = true;
    hasNot($render($view), 'FLEXI_DC_FORM_PARENT_PENDING', 'a reply to an approved comment has no approval note');

    $view->reply_to = 0;
    $view->parent_comment->approved = false;
    hasNot($render($view), 'FLEXI_DC_FORM_PARENT_PENDING', 'an existing reply has no approval note');


    echo $failures ? "FAILED:\n - " . implode("\n - ", $failures) . "\n" : '';
    echo "$checks checks " . ($failures ? count($failures) . ' failed' : 'passed') . "\n";
    exit($failures ? 1 : 0);
}
