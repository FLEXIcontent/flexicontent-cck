<?php
/**
 * The 'discussion' field (comments / questions): the HTML of the renderer and the checks of a new comment.
 * Runs the real helper and renderer classes with doubles of Joomla and of the database (canned rows), no bootstrap.
 *
 *   php tests/discussion-field.php            run the checks
 *   php tests/discussion-field.php --html F   also write a demo page (for a browser check of the script) to file F
 */
namespace Joomla\CMS {
    final class Factory {
        public static $app, $db;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($service) { return Factory::$db; } }; }
        public static function getDate($when = 'now') { return new class($when) {
            public function __construct(private $when) {}
            public function toSql() { return (new \DateTime('2026-12-07 10:00:00'))->modify(strpos($this->when, '-') === 0 ? $this->when : '+0 days')->format('Y-m-d H:i:s'); }
        }; }
    }
}
namespace Joomla\Registry {
    final class Registry {
        private $data;
        public function __construct($data = null) { $this->data = (array) $data; }
        public function get($key, $default = null) { return $this->data[$key] ?? $default; }
        public function set($key, $value) { $this->data[$key] = $value; }
    }
}
namespace Joomla\CMS\Language {
    final class Text {
        public static $texts = array();
        public static function _($key) { return self::$texts[$key] ?? $key; }
        public static function sprintf($key, ...$args) { return $key . '(' . implode(',', $args) . ')'; }
        public static function plural($key, $n) { return $key . ($n == 1 ? '_1' : '') . '[' . $n . ']'; }
    }
    final class Multilanguage { public static $on = false; public static function isEnabled() { return self::$on; } }
    final class LanguageHelper {
        public static function getContentLanguages($a, $b, $c) {
            return array('en-GB' => (object) array('title' => 'English', 'sef' => 'en', 'published' => 1),
                'ru-RU' => (object) array('title' => 'Russian', 'sef' => 'ru', 'published' => 1));
        }
    }
}
namespace Joomla\CMS\HTML {
    final class HTMLHelper { public static function _($key, ...$args) { return $key === 'date' ? substr($args[0], 0, 10) : ''; } }
}
namespace Joomla\CMS\Component {
    final class ComponentHelper {
        public static $register = 1;
        public static function getParams($option) { return new \Joomla\Registry\Registry($option === 'com_users' ? array('allowUserRegistration' => self::$register) : array()); }
    }
}
namespace Joomla\CMS\Router {
    final class Route { public static function _($url, $xhtml = true) { return $url; } }
}
namespace Joomla\CMS\Uri {
    final class Uri {
        public static function getInstance() { return new self; }
        public function toString() { return 'https://x.test/site/phone?a=1'; }
        public static function isInternal($url) { return strpos($url, 'https://x.test/') === 0; }
        public static function root($pathonly = false) { return $pathonly ? '/site' : 'https://x.test/site/'; }
    }
}
namespace Joomla\CMS\Session {
    final class Session { public static function getFormToken() { return 'tok123'; } }
}
namespace Joomla\CMS\Log {
    final class Log { const WARNING = 4; public static $messages = array(); public static function add($m, $p = 0, $c = '') { self::$messages[] = $m; } }
}
namespace Joomla\Database {
    interface DatabaseInterface {}
}
namespace {
    use Joomla\CMS\Factory;
    use Joomla\Registry\Registry;

    define('_JEXEC', 1);
    define('JPATH_ROOT', dirname(__DIR__));
    define('JPATH_ADMINISTRATOR', JPATH_ROOT . '/admin-does-not-exist');

    // Query builder double: the query is a string, the rows come from the handler of the database double
    final class QueryDouble {
        public $parts = array();
        public function __call($name, $args) { $this->parts[] = $name . ':' . (is_array($args[0] ?? null) ? implode(' AND ', $args[0]) : implode(' ', array_map('strval', $args))); return $this; }
        public function __toString() { return implode("\n", $this->parts); }
    }
    final class DbDouble {
        public $handler, $query = '', $log = array();
        public function getQuery($new = false) { return new QueryDouble; }
        public function quote($v) { return "'" . addslashes((string) $v) . "'"; }
        public $limits = array();
        public function setQuery($q, $offset = 0, $limit = 0) { $this->query = (string) $q; $this->log[] = $this->query; $this->limits[] = array($offset, $limit); return $this; }
        private function rows() { return call_user_func($this->handler, $this->query); }
        public function loadObjectList($key = '') { return $this->rows(); }
        public function loadObject() { return $this->rows()[0] ?? null; }
        public function loadResult() { $row = $this->rows()[0] ?? null; return $row ? current(get_object_vars($row)) : null; }
        public function loadColumn() { return array_map(function ($r) { return current(get_object_vars($r)); }, $this->rows()); }
        public function loadAssocList($key = '', $col = '') { $out = array(); foreach ($this->rows() as $r) $out[$r->$key] = $r->$col; return $out; }
        public function execute() { return true; }
        // As in Joomla: the row is taken by reference, an expression cannot be passed (a fatal error on the site)
        public $inserted = array();
        public function insertObject($t, &$o, $key = null) { $this->inserted[] = array($t, clone $o); return true; }
    }
    final class UserDouble {
        public $id, $name, $email, $groups, $levels, $editState;
        public function __construct($id = 0, $editState = false, $groups = array()) { $this->id = $id; $this->email = $id ? 'u' . $id . '@x.test' : ''; $this->editState = $editState; $this->groups = $groups; }
        public function authorise($action, $asset) { return $action === 'core.edit.state' && $this->editState; }
        public function getAuthorisedGroups() { return $this->groups; }
        public function getAuthorisedViewLevels() { return array(1); }
    }
    final class AppDouble {
        public $user;
        public function getIdentity() { return $this->user; }
        public function getLanguage() { return new class { public $loaded = array(); public function getTag() { return 'en-GB'; } public function load($n, $p = '', $l = null, $r = false) { $this->loaded[] = $n; return true; } }; }
        public function get($key, $default = null) { return $key === 'sitename' ? 'Shop' : $default; }
    }

    // Doubles of the FLEXIcontent helpers used by the discussion classes
    class flexicontent_html {
        public static function escapeShortcodes($html) { return str_ireplace('{flexi_', '&#123;flexi_', (string) $html); }
        public static function getReviewItemGroups($ids, $field) { $out = array(); foreach ($ids as $id) $out[$id] = array($id => 'en-GB'); return $out; }
        public static function dataFilter($v, $max, $type, $x) { $v = strip_tags((string) $v); if ($type === 'EMAIL') $v = filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : ''; return $max ? substr($v, 0, $max) : $v; }
    }
    class FlexicontentFields { public static function loadFieldConfig($f, $i) {} }

    require JPATH_ROOT . '/admin/helpers/discussion/renderer.php';

    $checks = 0; $failures = array();
    function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }
    function has($html, $needle, $label) { check(strpos($html, $needle) !== false, $label . ' (missing: ' . $needle . ')'); }
    function hasNot($html, $needle, $label) { check(strpos($html, $needle) === false, $label . ' (found: ' . $needle . ')'); }

    function comment($id, array $props = array()) {
        return (object) ($props + array('id' => $id, 'field_id' => 7, 'content_id' => 42, 'parent_id' => 0, 'thread_id' => $id, 'depth' => 0,
            'user_id' => 0, 'name' => 'Guest ' . $id, 'author_name' => 'Guest ' . $id, 'email' => '', 'text' => 'Text ' . $id, 'language' => 'en-GB',
            'state' => 1, 'approved' => 1, 'is_official' => 0, 'likes' => 0, 'dislikes' => 0, 'submit_date' => '2026-12-01 10:00:00'));
    }
    function field(array $params = array()) {
        return (object) array('id' => 7, 'name' => 'questions', 'label' => 'Questions', 'parameters' => new Registry($params));
    }

    $item = (object) array('id' => 42, 'title' => 'Phone', 'created_by' => 5, 'language' => 'en-GB', 'type_id' => 1, 'catid' => 3);

    Factory::$db  = $db = new DbDouble;
    Factory::$app = $app = new AppDouble;
    $app->user = new UserDouble(0);

    // Canned rows: the threads, the replies, the counts, users with an email
    $threads = $replies = array();
    $db->handler = function ($q) use (&$threads, &$replies) {
        if (strpos($q, 'c.parent_id = 0') !== false && strpos($q, 'COUNT(*)') === false) return $threads;
        if (strpos($q, 'c.parent_id > 0') !== false) return $replies;
        if (strpos($q, 'COUNT(*)') !== false) return array((object) array('n' => count($threads)));
        if (strpos($q, 'FROM #__users WHERE email') !== false) return strpos($q, 'taken@x.test') !== false ? array((object) array('id' => 3)) : array();
        return array();
    };


    /* *** 1. Text of a comment: escaped, links, line breaks *** */

    $html = FlexicontentDiscussionRenderer::textHtml("<b>Hi</b> see https://example.com/a?b=1&c=2.\nNext");
    has($html, '&lt;b&gt;Hi&lt;/b&gt;', 'html is escaped');
    has($html, '<a href="https://example.com/a?b=1&amp;c=2" rel="nofollow ugc noopener" target="_blank">', 'link is clickable, nofollow');
    has($html, '</a>.<br>', 'the final dot is not part of the link, line break kept');
    $html = FlexicontentDiscussionRenderer::textHtml('javascript:alert(1) "x" onmouseover=');
    hasNot($html, '<a ', 'only http(s) links');

    // Quotes: the lines that start with '> ' (the Quote button, the import of JComment)
    $html = FlexicontentDiscussionRenderer::textHtml("Anna:\n> first line\n> second <b>line</b>\n\nI agree");
    check(str_replace("\n", '', $html) === 'Anna:<blockquote class="fcdc-quote">first line<br>second &lt;b&gt;line&lt;/b&gt;</blockquote>I agree', 'a quote is a blockquote, its lines are kept, its html is escaped (' . $html . ')');
    $html = FlexicontentDiscussionRenderer::textHtml("> only a quote");
    check($html === '<blockquote class="fcdc-quote">only a quote</blockquote>', 'a text that is a quote');
    $html = FlexicontentDiscussionRenderer::textHtml("a > b\nx\n> q https://example.com/z\ny");
    has($html, 'a &gt; b', 'a > inside a line is not a quote');
    has($html, '<blockquote class="fcdc-quote">q <a href="https://example.com/z"', 'links work in a quote');
    has($html, '</blockquote>y', 'the text after a quote follows it');
    $html = FlexicontentDiscussionRenderer::textHtml("one\r\n>two\r\nthree");
    has($html, '<blockquote class="fcdc-quote">two</blockquote>three', 'Windows line breaks, the space after > is optional');


    /* *** 2. Comments mode, guest, nothing posted yet *** */

    $field = field(array('dc_submit_by' => 1, 'dc_max_length' => 500));
    $r     = new FlexicontentDiscussionRenderer($field, $item);
    $html  = $r->trigger(0, 'box1');
    has($html, 'data-fcdc-open="scroll"', 'trigger scrolls to the inline box');
    has($html, 'FLEXI_DC_ADD', 'no comments: add a comment');
    has($html, 'fcdc-trigger-empty', 'empty trigger class');
    has($html, 'data-fcdc-key="7_42"', 'key of field and item');
    has($r->trigger(3), 'FLEXI_DC_N[3]', 'count label');
    has($r->trigger(1), 'FLEXI_DC_N_1[1]', 'count label singular');
    has($r->trigger(1), 'data-fcdc-open="modal"', 'trigger opens the modal window');

    $html = $r->box(0);
    has($html, 'name="name"', 'guests give a name');
    has($html, 'type="email" name="email" maxlength="255" autocomplete="email" required', 'guest email required by default');
    has($html, 'maxlength="500"', 'text limit');
    has($html, 'data-max="500"', 'char counter');
    has($html, '<p class="fcdc-empty">', 'empty message shown');
    has($html, '<template class="fcdc-reply-tpl">', 'reply form template');
    has($html, 'fcdc-sort" hidden', 'no sorting with less than 2 threads');

    // Logged users only: a guest is asked to log in, no form
    $r    = new FlexicontentDiscussionRenderer(field(array('dc_submit_by' => 2)), $item);
    $html = $r->box(0);
    has($html, 'fcdc-login', 'login message for guests');
    hasNot($html, '<form', 'no form for guests');
    $r = new FlexicontentDiscussionRenderer(field(array('dc_submit_by' => 0)), $item);
    hasNot($r->box(0), 'fcdc-login', 'read only: no login message');
    hasNot($r->box(0), 'fcdc-empty', 'read only: nobody is invited to be the first');
    check(!$r->hasContent(0), 'read only without comments: nothing to display');
    check((bool) $r->hasContent(2), 'read only with comments: displayed');

    // The number is not displayed when it is zero
    has($html, '<span class="fcdc-total"></span>', 'no zero in the heading');
    has($r->box(3), '<span class="fcdc-total">3</span>', 'the number in the heading');

    // The message with the links, texts of the language file
    \Joomla\CMS\Language\Text::$texts = parse_ini_file(JPATH_ROOT . '/plugins/flexicontent_fields/discussion/en-GB.plg_flexicontent_fields_discussion.ini', false, INI_SCANNER_RAW);
    $login = '<a href="index.php?option=com_users&amp;view=login&amp;return=' . rawurlencode(base64_encode('https://x.test/site/phone?a=1')) . '" rel="nofollow">Log in</a>';
    $reg   = '<a href="index.php?option=com_users&amp;view=registration" rel="nofollow">register</a>';
    $r     = new FlexicontentDiscussionRenderer(field(array('dc_submit_by' => 2)), $item);
    check((bool) $r->hasContent(0), 'a guest who can log in sees the box');
    has($r->box(0), '<p class="fcdc-login">No comments yet. ' . $login . ' or ' . $reg . ' to write the first one.</p>', 'one invitation without comments');
    hasNot($r->box(0), 'Be the first', 'no second message');
    has($r->box(2), '<p class="fcdc-login">' . $login . ' or ' . $reg . ' to comment.</p>', 'the invitation above the comments');
    \Joomla\CMS\Component\ComponentHelper::$register = 0;
    has($r->box(0), 'No comments yet. ' . $login . ' to write the first one.', 'no registration link when the site does not allow it');
    \Joomla\CMS\Component\ComponentHelper::$register = 1;
    \Joomla\CMS\Language\Multilanguage::$on = true;
    has($r->box(0), 'view=registration&amp;lang=en-GB"', 'the links are in the language of the page');
    \Joomla\CMS\Language\Multilanguage::$on = false;
    $r->setReturnUrl('https://x.test/site/other');
    has($r->box(0), rawurlencode(base64_encode('https://x.test/site/other')), 'an AJAX box returns to the page');
    $r = new FlexicontentDiscussionRenderer(field(array('dc_submit_by' => 2, 'dc_mode' => 'questions')), $item);
    has($r->box(0), 'No questions yet. ', 'questions mode');
    \Joomla\CMS\Language\Text::$texts = array();


    /* *** 3. Threads: nesting, levels, mention, collapse, own and pending comments *** */

    $app->user = new UserDouble(9);
    $threads = array(comment(1, array('text' => 'Root')), comment(2));
    $replies = array(
        comment(11, array('parent_id' => 1, 'thread_id' => 1, 'depth' => 1, 'user_id' => 9, 'author_name' => 'Me')),
        comment(12, array('parent_id' => 11, 'thread_id' => 1, 'depth' => 2, 'author_name' => 'Ann')),
        comment(13, array('parent_id' => 12, 'thread_id' => 1, 'depth' => 2, 'author_name' => 'Bob')),
        comment(14, array('parent_id' => 1, 'thread_id' => 1, 'depth' => 1, 'approved' => 0, 'user_id' => 9, 'author_name' => 'Me')),
    );
    $field = field(array('dc_submit_by' => 2, 'dc_reply_levels' => 2, 'dc_replies_shown' => 3));
    $r     = new FlexicontentDiscussionRenderer($field, $item);
    $html  = $r->box(2);

    has($html, 'fcdc-sort">', 'sorting shown with 2 threads');
    has($html, 'id="fcdc-c-1"', 'thread 1');
    has($html, 'fcdc-reply-item fcdc-level-1">', 'level 1 reply');
    has($html, 'fcdc-reply-item fcdc-level-2">', 'level 2 reply');
    check(substr_count($html, 'fcdc-level-3') === 0, 'no level deeper than the setting');
    has($html, '<span class="fcdc-mention">', 'the reply deeper than the last level mentions whom it answers');
    check(preg_match('~id="fcdc-c-13".*?fcdc-mention.*?Ann~s', $html) === 1, 'mention names the parent author');
    // Order: 11, 12, 13 (depth first), then 14
    check(strpos($html, 'fcdc-c-11') < strpos($html, 'fcdc-c-12') && strpos($html, 'fcdc-c-13') < strpos($html, 'fcdc-c-14'), 'depth first order');
    has($html, 'hidden data-fcdc-collapsed="1">', 'replies over the shown number are collapsed');
    has($html, 'FLEXI_DC_SHOW_MORE_REPLIES_1[1]', 'show 1 more reply');
    has($html, 'FLEXI_DC_REPLIES_N[4]', 'number of replies');
    has($html, 'fcdc-comment is-own', 'own comment');
    has($html, 'fcdc-comment is-pending is-own', 'own pending comment');
    has($html, '<span class="fcdc-pending">', 'pending label');
    // Own comment: vote buttons inactive and say why when clicked. Pending comment: no votes, no reply
    check(preg_match('~id="fcdc-c-11".*?data-vote="1" aria-pressed="false" title="FLEXI_DC_ERR_OWN_VOTE" aria-disabled="true" data-fcdc-reason="FLEXI_DC_ERR_OWN_VOTE"~s', $html) === 1, 'no vote for own comment');
    check(preg_match('~id="fcdc-c-12".*?data-vote="1" aria-pressed="(?:true|false)" title="FLEXI_DC_LIKE">~s', $html) === 1, 'votes for the comments of others');
    check(preg_match('~id="fcdc-c-14".*?<footer class="fcdc-actions"></footer>~s', $html) === 1, 'pending comment has no actions');
    hasNot($html, 'fcdc-moderate', 'no moderation for a visitor');
    has($html, 'class="fcdc-vote fcdc-vote-down', 'dislike button by default');

    // Moderator of the item
    $app->user = new UserDouble(8, true);
    $r    = new FlexicontentDiscussionRenderer($field, $item);
    $html = $r->box(2);
    has($html, 'fcdc-moderate', 'moderation buttons');
    has($html, 'data-action="approve"', 'approve a pending comment');

    // No replies
    $r    = new FlexicontentDiscussionRenderer(field(array('dc_reply_levels' => 0, 'dc_submit_by' => 2)), $item);
    hasNot($r->box(2), 'class="fcdc-btn fcdc-btn-link fcdc-reply"', 'no reply button without reply levels');

    // Text likes, no dislikes
    $r    = new FlexicontentDiscussionRenderer(field(array('dc_likes_style' => 'text', 'dc_dislikes' => 0)), $item);
    $html = $r->box(2);
    hasNot($html, 'fcdc-vote-down', 'no dislike button');
    check(preg_match('~fcdc-vote-up[^>]*><span>FLEXI_DC_LIKE</span>~', $html) === 1, 'text like button');


    /* *** 4. Questions mode: one answer level, official answers with a badge and a chip *** */

    $app->user = new UserDouble(9);
    $threads = array(comment(1, array('text' => 'Does it fit?')));
    $replies = array(
        comment(21, array('parent_id' => 1, 'thread_id' => 1, 'depth' => 1, 'user_id' => 5, 'author_name' => 'Shop', 'is_official' => 1)),
        comment(22, array('parent_id' => 21, 'thread_id' => 1, 'depth' => 1, 'author_name' => 'Ann')),
    );
    $field = field(array('dc_mode' => 'questions', 'dc_reply_levels' => 5, 'dc_official_label' => 'Seller'));
    check(FlexicontentDiscussion::maxDepth($field) === 1, 'questions: one level of answers');
    $r    = new FlexicontentDiscussionRenderer($field, $item);
    $html = $r->box(1);
    has($html, 'FLEXI_DC_Q_TITLE', 'questions texts');
    has($html, 'fcdc-comment is-official', 'official answer');
    has($html, '<span class="fcdc-badge">Seller</span>', 'badge label');
    has($html, 'FLEXI_DC_Q_ANSWERED_BY(Seller)', 'answered by chip');
    has($html, 'FLEXI_DC_Q_REPLY', 'answer button');
    hasNot($html, 'fcdc-level-2', 'answers stay at level 1');
    has($r->trigger(0), 'FLEXI_DC_Q_ADD', 'ask a question');

    // A translated comment: the note (machine or by the site) and the toggle of the original, the note is optional
    $translated = comment(60, array('text' => 'Переклад', 'original_text' => 'Original', 'translated' => 'uk-UA', 'translation_engine' => 'deepl'));
    $html = (new FlexicontentDiscussionRenderer(field(), $item))->comment($translated, 0);
    has($html, '<p class="fcdc-translated">FLEXI_DC_TRANSLATED <button type="button" class="fcdc-btn-link fcdc-toggle-original"', 'a machine translation is told so');
    has($html, '<div class="fcdc-original" hidden>Original</div>', 'the original can be shown');
    $translated->translation_engine = '';
    has((new FlexicontentDiscussionRenderer(field(), $item))->comment($translated, 0), 'FLEXI_DC_TRANSLATED_MANUAL ', 'a translation of the site is not called a machine translation');
    $html = (new FlexicontentDiscussionRenderer(field(array('dc_translation_note' => 0)), $item))->comment($translated, 0);
    has($html, '<p class="fcdc-translated"><button type="button" class="fcdc-btn-link fcdc-toggle-original" data-alt="FLEXI_DC_SHOW_TRANSLATION">FLEXI_DC_SHOW_ORIGINAL</button></p>',
        'without the note only the toggle is shown');
    hasNot($html, 'FLEXI_DC_TRANSLATED', 'without the note no note');

    // Official: item owner and groups
    check(FlexicontentDiscussion::isOfficial($field, $item, new UserDouble(5)), 'item owner is official');
    check(!FlexicontentDiscussion::isOfficial($field, $item, new UserDouble(6)), 'other user is not official');
    check(FlexicontentDiscussion::isOfficial(field(array('dc_official_groups' => array('12'))), $item, new UserDouble(6, false, array(2, 12))), 'member of an official group');
    check(!FlexicontentDiscussion::isOfficial($field, $item, new UserDouble(0)), 'guest is never official');


    /* *** 5. Permissions and approval *** */

    check(!FlexicontentDiscussion::canPost(field(array('dc_submit_by' => 2)), new UserDouble(0)), 'guest cannot post when logged users only');
    check(FlexicontentDiscussion::canPost(field(array('dc_submit_by' => 1)), new UserDouble(0)), 'anyone can post');
    check(!FlexicontentDiscussion::canVote(field(), new UserDouble(0)), 'guest cannot like by default');
    check((bool) FlexicontentDiscussion::canVote(field(array('dc_likes' => 2)), new UserDouble(0)), 'guests like when allowed');
    check(FlexicontentDiscussion::needsApproval(field(), $item, new UserDouble(0)), 'guests are moderated by default');
    check(!FlexicontentDiscussion::needsApproval(field(), $item, new UserDouble(9)), 'users are not moderated by default');
    check(FlexicontentDiscussion::needsApproval(field(array('dc_approval' => 2)), $item, new UserDouble(9)), 'all moderated');
    check(!FlexicontentDiscussion::needsApproval(field(array('dc_approval' => 2)), $item, new UserDouble(5)), 'item owner never moderated');
    check(!FlexicontentDiscussion::needsApproval(field(array('dc_approval' => 2)), $item, new UserDouble(8, true)), 'moderator never moderated');


    /* *** 6. A new comment: the checks before saving *** */

    $post = function ($params, $user, $data) use ($item) {
        $errors = array();
        $result = FlexicontentDiscussion::post(field($params), $item, $user, $data, $errors);
        return array($result, $errors);
    };

    list($res, $err) = $post(array('dc_submit_by' => 1), new UserDouble(0), array('text' => "  \x01\n ", 'name' => '', 'email' => 'bad'));
    check($res === null && in_array('FLEXI_DC_ERR_TEXT', $err) && in_array('FLEXI_DC_ERR_NAME', $err) && in_array('FLEXI_DC_ERR_EMAIL', $err), 'empty text, name and bad email are refused');

    list($res, $err) = $post(array('dc_submit_by' => 1, 'dc_max_length' => 10), new UserDouble(0), array('text' => 'Привет, мир!', 'name' => 'A', 'email' => 'a@x.test'));
    check(in_array('FLEXI_DC_ERR_TOO_LONG(10)', $err), 'too long (counted in characters)');

    list($res, $err) = $post(array('dc_submit_by' => 1, 'dc_max_length' => 10), new UserDouble(0), array('text' => 'I <3 it, very much', 'name' => 'A', 'email' => 'a@x.test'));
    check(in_array('FLEXI_DC_ERR_TOO_LONG(10)', $err), "the text after a '<' is not cut off");
    list($res, $err) = $post(array('dc_submit_by' => 1, 'dc_max_length' => 12), new UserDouble(0), array('text' => 'Привет, мир!', 'name' => 'A', 'email' => 'taken@x.test'));
    check($err === array('FLEXI_DC_ERR_PLEASE_LOGIN'), 'multibyte text within the limit; email of an account asks to log in');

    list($res, $err) = $post(array('dc_submit_by' => 1, 'dc_guest_email' => 0), new UserDouble(0), array('text' => 'Hi', 'name' => 'A', 'email' => '', 'parent_id' => 999));
    check($err === array('FLEXI_DC_ERR_PARENT'), 'email optional when not required');

    list($res, $err) = $post(array('dc_submit_by' => 2), new UserDouble(0), array('text' => 'Hi'));
    check($err === array('FLEXI_DC_ERR_LOGIN_REQUIRED'), 'guest must log in');

    list($res, $err) = $post(array('dc_reply_levels' => 0), new UserDouble(9), array('text' => 'Hi', 'parent_id' => 1));
    check(in_array('FLEXI_DC_ERR_NO_REPLIES', $err), 'no replies allowed');

    list($res, $err) = $post(array(), new UserDouble(9), array('text' => 'Hi', 'parent_id' => 999));
    check(in_array('FLEXI_DC_ERR_PARENT', $err), 'unknown parent refused');

    // Visible comments: approved, own, or of moderated items; the language condition
    $app->user = new UserDouble(9);
    $where = implode(' AND ', FlexicontentDiscussion::visibleWhere($db, 7, array(42), 'ru-RU'));
    has($where, '(c.approved = 1 OR c.user_id = 9)', 'visible: approved or own');
    has($where, "c.language LIKE 'ru-%'", 'readable language');
    has($where, 'c.field_id = 7', 'only the comments of the field (two fields on one item)');


    // Like / dislike: the vote is stored, the counters change by the vote of the user. They are not recalculated
    // from the votes: imported comments have more likes than stored votes (JComment counters)
    $app->user = new UserDouble(9);
    $myVote = 0;
    $db->handler = function ($q) use (&$myVote) {
        if (strpos($q, 'select:comment_id, vote') !== false) return $myVote ? array((object) array('comment_id' => 5, 'vote' => $myVote)) : array();
        return array();
    };
    $db->inserted = array();
    $db->log = array();
    // A like added to 7 imported likes: 8, the imported likes are kept
    $result = FlexicontentDiscussion::vote(5, 1);
    has(implode("\n", $db->log), 'SET likes = GREATEST(0, likes + 1), dislikes = GREATEST(0, dislikes + 0) WHERE id = 5', 'a like adds one like');
    check(count($db->inserted) === 1 && $db->inserted[0][0] === '#__flexicontent_comments_votes', 'a like is stored');
    check(($db->inserted[0][1]->comment_id ?? 0) === 5 && $db->inserted[0][1]->user_id === 9 && $db->inserted[0][1]->vote === 1, 'the stored vote is the like of the user');
    hasNot(implode("\n", $db->log), 'SUM(vote', 'the counters are not recalculated from the stored votes (imported likes would be lost)');
    check($result['my'] === 1, 'the vote of the user is returned');

    // The like again: removed, one like less
    $myVote = 1;
    $db->inserted = array();
    $db->log = array();
    $result = FlexicontentDiscussion::vote(5, 1);
    check($result['my'] === 0 && !$db->inserted, 'the same vote again removes it');
    has(implode("\n", $db->log), 'SET likes = GREATEST(0, likes + -1), dislikes = GREATEST(0, dislikes + 0)', 'removing the like removes one like, not all');

    // A dislike replaces the like: one like less, one dislike more
    $db->log = array();
    $result = FlexicontentDiscussion::vote(5, -1);
    has(implode("\n", $db->log), 'SET likes = GREATEST(0, likes + -1), dislikes = GREATEST(0, dislikes + 1)', 'the other vote replaces it');
    check($result['my'] === -1, 'the dislike of the user');

    // The counters returned are the ones of the comment after the change
    $db->log = array();
    $db->handler = function ($q) {
        if (strpos($q, 'SELECT likes, dislikes FROM #__flexicontent_comments WHERE id = 5') !== false) return array((object) array('likes' => 8, 'dislikes' => 2));
        return array();
    };
    $result = FlexicontentDiscussion::vote(5, 1);
    check($result === array('likes' => 8, 'dislikes' => 2, 'my' => 1), 'the counters of the comment are returned: 7 imported likes + the like of the user');


    /* *** Hidden threads for search engines: after the visible page, displayed by the 'more' button *** */

    $app->user = new UserDouble(0);
    $db->handler = function ($q) use (&$threads, &$replies) {
        if (strpos($q, 'c.parent_id = 0') !== false && strpos($q, 'COUNT(*)') === false) return $threads;
        if (strpos($q, 'c.parent_id > 0') !== false) return $replies;
        if (strpos($q, 'COUNT(*)') !== false) return array((object) array('n' => $GLOBALS['threads_total']));
        return array();
    };
    $replies = array();
    $threads = array(comment(1), comment(2), comment(3), comment(4));
    $GLOBALS['threads_total'] = 6;
    $rh = new FlexicontentDiscussionRenderer(field(array('dc_page_size' => 2, 'dc_page_hidden' => 2)), $item);
    $db->limits = array();
    $html = $rh->box(6);
    check(in_array(array(0, 4), $db->limits, true), 'the page and the hidden threads are read at once (2 + 2)');
    has($html, '<li class="fcdc-thread" data-id="2">', 'the threads of the page are visible');
    has($html, '<li class="fcdc-thread" data-id="3" hidden data-fcdc-later="1">', 'the next threads are hidden, in the page');
    has($html, '<li class="fcdc-thread" data-id="4" hidden data-fcdc-later="1">', 'every hidden thread');
    has($html, 'class="fcdc-btn fcdc-more" data-offset="4" data-more="1"', 'the button shows the hidden threads, then loads from the 5th');
    check($rh->scriptData()['page'] === 2, 'the script knows the size of a page');

    // All the threads in the page: the button only shows the hidden ones
    $GLOBALS['threads_total'] = 4;
    has($rh->box(4), 'class="fcdc-btn fcdc-more" data-offset="4" data-more="0"', 'nothing more to load');

    // No hidden thread: only the page, the button hidden when everything is displayed
    $rn = new FlexicontentDiscussionRenderer(field(array('dc_page_size' => 4, 'dc_page_hidden' => 0)), $item);
    $html = $rn->box(4);
    hasNot($html, 'data-fcdc-later', 'hidden threads disabled');
    has($html, 'class="fcdc-btn fcdc-more" hidden data-offset="4" data-more="0"', 'everything displayed: no button');

    // The box loaded by the script (modal window): only the page
    $db->limits = array();
    $rh->box(6, '', false);
    check(in_array(array(0, 2), $db->limits, true), 'a box loaded by the script reads only the page');
    check(FlexicontentDiscussionRenderer::class && (new FlexicontentDiscussionRenderer(field(), $item))->context()->page_hidden === 20, '20 hidden threads by default');
    check((new FlexicontentDiscussionRenderer(field(array('dc_page_hidden' => 500)), $item))->context()->page_hidden === 100, 'at most 100 hidden threads');
    $threads = array();


    /* *** Reactions *** */

    $D = 'FlexicontentDiscussion';
    check($D::reactionsOf(field(array('dc_reactions' => 0))) === array(), 'reactions disabled: none offered');
    check($D::reactionsOf(field()) === $D::REACTIONS_DEFAULT, 'reactions on by default, the default set');
    check($D::reactionsOf(field(array('dc_reactions_set' => array('fire', 'like', 'bogus')))) === array('like', 'fire'), 'selected set: known names only, in the order of the reactions');
    check($D::reactionsOf(field(array('dc_reactions_set' => 'sad|love'))) === array('love', 'sad'), 'selected set saved as a string');
    check(!in_array('like', $D::REACTIONS_DEFAULT, true), 'no thumbs up by default (the like button is next to it)');
    check($D::reactionName('Laugh') === 'haha' && $D::reactionName('sad') === 'sad' && $D::reactionName('heart') === 'love' && $D::reactionName('xyz') === '', 'imported reaction names');
    check($D::canReact(field(), new UserDouble(0)) === false && $D::canReact(field(), new UserDouble(3)) === true, 'logged users react by default');
    check($D::canReact(field(array('dc_reactions' => 2)), new UserDouble(0)) === true, 'anyone: guests react');
    check($D::canReact(field(array('dc_reactions' => 0)), new UserDouble(3)) === false, 'disabled: nobody reacts');
    // Every icon set has an icon for every reaction, and its license
    foreach ($D::REACTION_ICON_SETS as $set => $ext)
    {
        $dir = JPATH_ROOT . '/plugins/flexicontent_fields/discussion/images/reactions/' . $set;

        foreach ($D::REACTIONS as $name)
        {
            check($ext === '' ? $D::REACTION_CHARS[$name] !== '' : is_file($dir . '/' . $name . '.' . $ext), 'icon of the reaction ' . $name . ' in the set ' . $set);
        }

        $ext === '' || check(is_file($dir . '/LICENSE.txt') && is_file($dir . '/index.html'), 'license of the icon set ' . $set);
    }
    check($D::reactionIconSet(field()) === 'flat' && $D::reactionIconSet(field(array('dc_reactions_icons' => '../x'))) === 'flat', 'icon set: Fluent Flat by default and for an unknown set');
    check($D::reactionIconSet(field(array('dc_reactions_icons' => '3d'))) === '3d', 'icon set of the field');
    has($D::reactionIcon('3d', 'love', 24), 'src="/site/plugins/flexicontent_fields/discussion/images/reactions/3d/love.png" width="24" height="24"', '3D set: png images');
    has($D::reactionIcon('noto', 'fire'), 'reactions/noto/fire.svg', 'Noto set');
    has($D::reactionIcon('hc', 'sad', 16), 'class="fcdc-emoji fcdc-emoji-mask" style="width:16px;height:16px;--fcdc-emoji:url(/site/plugins/flexicontent_fields/discussion/images/reactions/hc/sad.svg)"', 'monochrome set: a mask in the color of the text');
    has($D::reactionIcon('system', 'love', 20), '>' . "\u{2764}\u{FE0F}" . '</span>', 'system set: the emoji character');
    hasNot($D::reactionIcon('system', 'love'), '<img', 'system set: no image');

    // The numbers: the imported reactions (attribs) and the reactions of the visitors added together
    $db->handler = function ($q) {
        if (strpos($q, 'FROM #__flexicontent_comments_reactions') !== false && strpos($q, 'GROUP BY') !== false)
            return array((object) array('comment_id' => 5, 'reaction' => 'love', 'n' => 2), (object) array('comment_id' => 5, 'reaction' => 'sad', 'n' => 1),
                (object) array('comment_id' => 6, 'reaction' => 'bogus', 'n' => 4));
        return array();
    };
    $counts = $D::reactionCounts(array(comment(5, array('attribs' => '{"reactions":{"sad":2,"like":3,"laugh":1,"other":9}}')), comment(6)));
    check($counts[5] === array('sad' => 3, 'like' => 3, 'haha' => 1, 'love' => 2), 'imported and given reactions added together');
    check($counts[6] === array(), 'unknown reactions ignored');
    check($D::reactionCounts(array()) === array(), 'no comments: no query');

    // One reaction per user: a new reaction is stored, another one replaces it, the same one again is removed
    $app->user = new UserDouble(9);
    $db->inserted = array();
    $db->log = array();
    $db->handler = function ($q) {
        if (strpos($q, 'GROUP BY') !== false) return array((object) array('comment_id' => 5, 'reaction' => 'fire', 'n' => 1));
        return array();
    };
    $result = $D::react(comment(5), 'fire');
    check($result === array('counts' => array('fire' => 1), 'my' => array('fire')), 'a reaction is added');
    check(count($db->inserted) === 1 && $db->inserted[0][0] === '#__flexicontent_comments_reactions' && $db->inserted[0][1]->reaction === 'fire' && $db->inserted[0][1]->user_id === 9, 'the reaction of the user is stored');

    // The same reaction again: removed, nothing stored
    $mine_now = array('fire');
    $db->inserted = array();
    $db->log = array();
    $db->handler = function ($q) use (&$mine_now) {
        if (strpos($q, 'select:comment_id, reaction') !== false)
            return array_map(function ($r) { return (object) array('comment_id' => 5, 'reaction' => $r); }, $mine_now);
        return array();
    };
    $result = $D::react(comment(5), 'fire');
    check($result['my'] === array() && !$db->inserted, 'the same reaction again removes it');
    has(implode("\n", $db->log), "delete:#__flexicontent_comments_reactions\nwhere:comment_id = 5\nwhere:user_id = 9\nwhere:ip = ''", 'the reaction of the user is deleted');

    // Another reaction: replaces the reaction of the user
    $db->inserted = array();
    $db->log = array();
    $result = $D::react(comment(5), 'love');
    check($result['my'] === array('love'), 'another reaction replaces it: one reaction per user');
    check(count($db->inserted) === 1 && $db->inserted[0][1]->reaction === 'love', 'the new reaction is stored');
    hasNot(implode("\n", $db->log), "reaction = 'fire'", 'all the reactions of the user are deleted, not only one');

    // Several reactions given before (when they were allowed): one of them keeps only it
    $mine_now = array('fire', 'love');
    $db->inserted = array();
    $result = $D::react(comment(5), 'fire');
    check($result['my'] === array('fire') && count($db->inserted) === 1, 'several old reactions: the chosen one stays alone');

    // The HTML: pills under the text, the add button in the footer
    $db->handler = function ($q) {
        if (strpos($q, 'GROUP BY') !== false) return array((object) array('comment_id' => 5, 'reaction' => 'love', 'n' => 2));
        if (strpos($q, 'select:comment_id, reaction') !== false) return array((object) array('comment_id' => 5, 'reaction' => 'love'));
        return array();
    };
    $app->user = new UserDouble(9);
    $rr = new FlexicontentDiscussionRenderer(field(), $item);
    $c5 = comment(5, array('attribs' => '{"reactions":{"sad":1,"like":4}}'));
    $rr->prepare(array($c5));
    $html = $rr->comment($c5);
    has($html, '<div class="fcdc-reactions" data-comment="5">', 'the reactions of the comment');
    has($html, 'class="fcdc-reaction is-active" data-reaction="love" aria-pressed="true" title="FLEXI_DC_REACTION_LOVE"', 'own reaction is active');
    has($html, 'src="/site/plugins/flexicontent_fields/discussion/images/reactions/flat/love.svg" width="16" height="16"', 'local icon of the default set, pill size');
    has($html, '<span class="fcdc-reaction-count">2</span>', 'count of the reaction');
    has($html, 'data-reaction="sad" aria-pressed="false"', 'imported reaction shown');
    hasNot($html, 'data-reaction="like"', 'a reaction not offered by the field is not shown');
    check(strpos($html, 'fcdc-reactions') < strpos($html, '<footer'), 'the pills are under the text, before the actions');
    has($html, '<button type="button" class="fcdc-react-add" aria-haspopup="true" aria-expanded="false" title="FLEXI_DC_ADD_REACTION">', 'add reaction button');
    check(strpos($html, 'fcdc-react-add') < strpos($html, 'fcdc-reply'), 'the add button is before the reply button');
    check(array_column($rr->scriptData()['reactions'], 'name') === $D::REACTIONS_DEFAULT, 'the window offers the reactions of the field');
    has($rr->scriptData()['reactions'][0]['icon'], 'reactions/flat/love.svg" width="24" height="24"', 'the window has the icons of the set, larger');
    $rs = new FlexicontentDiscussionRenderer(field(array('dc_reactions_icons' => 'system')), $item);
    $rs->prepare(array($c5));
    has($rs->comment($c5), 'fcdc-emoji-char', 'the icon set of the field is used in the pills');
    has($rs->scriptData()['reactions'][0]['icon'], 'fcdc-emoji-char', 'and in the window');

    // Own comment: no add button, the pills only show the numbers
    $own = comment(5, array('user_id' => 9, 'attribs' => '{"reactions":{"sad":1}}'));
    $html = $rr->comment($own);
    hasNot($html, 'fcdc-react-add', 'no add button on the own comment');
    has($html, 'aria-disabled="true" data-fcdc-reason="FLEXI_DC_ERR_OWN_REACTION"', 'own comment: the pills say why they cannot be used');

    // Guest, reactions of logged users: the button says to log in, nothing offered by the window
    $app->user = new UserDouble(0);
    $rg = new FlexicontentDiscussionRenderer(field(), $item);
    $html = $rg->comment(comment(6));
    has($html, 'class="fcdc-react-add" aria-haspopup="true" aria-expanded="false" title="FLEXI_DC_ERR_LOGIN_TO_REACT" aria-disabled="true"', 'guest: log in to react');
    has($html, '<div class="fcdc-reactions" data-comment="6"></div>', 'no reaction: empty container (hidden by the style)');
    check($rg->scriptData()['reactions'] === array(), 'guest: nothing in the window');
    $rg = new FlexicontentDiscussionRenderer(field(array('dc_reactions' => 2)), $item);
    has($rg->comment(comment(6)), 'class="fcdc-react-add" aria-haspopup="true" aria-expanded="false" title="FLEXI_DC_ADD_REACTION">', 'anyone: guests can react');

    // Pending comments and disabled reactions: nothing
    hasNot($rg->comment(comment(7, array('approved' => 0))), 'fcdc-react', 'pending comment: no reactions');
    $ro = new FlexicontentDiscussionRenderer(field(array('dc_reactions' => 0)), $item);
    hasNot($ro->comment(comment(6, array('attribs' => '{"reactions":{"sad":1}}'))), 'fcdc-react', 'reactions disabled: nothing');


    /* *** Quote button, notifications of the commenters (subscriptions) *** */

    // The form: the checkbox under the text, ticked by the option or when a logged user is subscribed
    $db->handler = function ($q) { return array(); };
    $f = new FlexicontentDiscussionRenderer(field(array('dc_submit_by' => 1)), $item);
    $form = $f->form(false);
    has($form, '<input type="hidden" name="subscribe" value="0" />', 'the form sends 0 when the box is not ticked');
    has($form, '<input type="checkbox" name="subscribe" value="1" />', 'the box is not ticked at first (the option Yes)');
    has($form, 'FLEXI_DC_SUBSCRIBE', 'the box has its text');
    has((new FlexicontentDiscussionRenderer(field(array('dc_submit_by' => 1, 'dc_subscribe' => 2)), $item))->form(false), 'name="subscribe" value="1" checked />', 'ticked by default (the option Yes, checked by default)');
    hasNot((new FlexicontentDiscussionRenderer(field(array('dc_submit_by' => 1, 'dc_subscribe' => 0)), $item))->form(false), 'subscribe', 'the option No: no box');
    has((new FlexicontentDiscussionRenderer(field(array('dc_submit_by' => 1)), $item))->form(true), 'FLEXI_DC_SUBSCRIBE', 'the reply form has the box');
    $app->user = new UserDouble(9);
    $db->handler = function ($q) { return strpos($q, 'FROM #__flexicontent_comments_subscriptions') !== false ? array((object) array('1' => 1)) : array(); };
    has((new FlexicontentDiscussionRenderer(field(array('dc_submit_by' => 1)), $item))->form(false), 'name="subscribe" value="1" checked />', 'a logged user who is subscribed sees the box ticked');
    $db->handler = function ($q) { return array(); };
    hasNot((new FlexicontentDiscussionRenderer(field(array('dc_submit_by' => 1)), $item))->form(false), 'checked', 'a logged user who is not subscribed sees it not ticked');
    $app->user = new UserDouble(0);

    // A guest who ticks the box must give an email
    list($res, $err) = $post(array('dc_submit_by' => 1, 'dc_guest_email' => 0), new UserDouble(0), array('text' => 'Hi', 'name' => 'A', 'email' => '', 'parent_id' => 999, 'subscribe' => 1));
    check(in_array('FLEXI_DC_ERR_SUBSCRIBE_EMAIL', $err), 'a guest who ticks the box without an email is told');
    list($res, $err) = $post(array('dc_submit_by' => 1, 'dc_guest_email' => 0), new UserDouble(0), array('text' => 'Hi', 'name' => 'A', 'email' => '', 'parent_id' => 999, 'subscribe' => 0));
    check(!in_array('FLEXI_DC_ERR_SUBSCRIBE_EMAIL', $err), 'the box not ticked: no email needed');
    list($res, $err) = $post(array('dc_submit_by' => 1, 'dc_guest_email' => 0, 'dc_subscribe' => 0), new UserDouble(0), array('text' => 'Hi', 'name' => 'A', 'email' => '', 'parent_id' => 999, 'subscribe' => 1));
    check(!in_array('FLEXI_DC_ERR_SUBSCRIBE_EMAIL', $err), 'the option No: the box is ignored');

    // Subscribing: the address is lowercased, once per content, with a secret token
    $db->handler = function ($q) { return array(); };
    $db->inserted = array();
    $token = FlexicontentDiscussionSubscriptions::subscribe(7, 42, 0, ' Ann@X.test ');
    check(preg_match('/^[0-9a-f]{32}$/', $token) === 1, 'the token is 32 hex digits');
    check(count($db->inserted) === 1 && $db->inserted[0][0] === '#__flexicontent_comments_subscriptions'
        && $db->inserted[0][1]->email === 'ann@x.test' && $db->inserted[0][1]->content_id === 42 && $db->inserted[0][1]->field_id === 7 && $db->inserted[0][1]->token === $token
        && $db->inserted[0][1]->confirmed === 1, 'the subscription of an account is stored and used at once');
    check(FlexicontentDiscussionSubscriptions::subscribe(7, 42, 0, 'not an email') === '' && count($db->inserted) === 1, 'a bad address is not stored');
    $db->handler = function ($q) { return strpos($q, 'SELECT id, token, user_id') !== false ? array((object) array('id' => 3, 'token' => str_repeat('c', 32), 'user_id' => 0)) : array(); };
    $db->inserted = array(); $db->log = array();
    check(FlexicontentDiscussionSubscriptions::subscribe(7, 42, 9, 'ann@x.test') === str_repeat('c', 32) && !$db->inserted, 'the same address again keeps its subscription and token');
    has(implode("\n", $db->log), 'UPDATE #__flexicontent_comments_subscriptions SET user_id = 9, confirmed = 1 WHERE id = 3', 'a guest address that logged in is linked to the account, there is nothing left to confirm');
    check(FlexicontentDiscussionSubscriptions::getByToken('nonsense') === null, 'a token that is not hex is refused before the query');

    // The recipients: not the author, each address once
    $subs = array(
        (object) array('id' => 1, 'user_id' => 0, 'email' => 'ann@x.test', 'token' => 'a'),
        (object) array('id' => 2, 'user_id' => 9, 'email' => 'u9@x.test', 'token' => 'b'),
        (object) array('id' => 3, 'user_id' => 0, 'email' => 'Ann@X.test', 'token' => 'c'),
        (object) array('id' => 4, 'user_id' => 0, 'email' => 'bob@x.test', 'token' => 'd'),
        (object) array('id' => 5, 'user_id' => 11, 'email' => 'author@x.test', 'token' => 'e'),
    );
    $db->handler = function ($q) use ($subs) { return strpos($q, 'FROM #__flexicontent_comments_subscriptions') !== false ? $subs : array(); };
    $db->log = array(); $db->limits = array();
    $got = FlexicontentDiscussionSubscriptions::recipients((object) array('field_id' => 7, 'user_id' => 11, 'email' => 'AUTHOR@x.test'), array(42, 43));
    check(array_column($got, 'id') === array(1, 2, 4), 'the author and the repeated address are left out');
    has(implode("\n", $db->log), 'field_id = 7 AND content_id IN (42,43)', 'the subscribers of the field, of the content and of its language versions');
    has(implode("\n", $db->log), 'AND confirmed = 1 ORDER BY', 'a guest who has not confirmed gets no email');
    check(array_column(FlexicontentDiscussionSubscriptions::recipients((object) array('field_id' => 7, 'user_id' => 9, 'email' => ''), array(42)), 'id') === array(1, 4, 5), 'a logged author is left out by the account, even with another address');
    check(FlexicontentDiscussionSubscriptions::recipients((object) array('field_id' => 7, 'user_id' => 0, 'email' => ''), array()) === array(), 'no content: nobody');

    // Whose comment is answered
    $parent = (object) array('user_id' => 9, 'email' => 'old@x.test');
    check(FlexicontentDiscussionSubscriptions::answersSubscriber($parent, (object) array('user_id' => 9, 'email' => 'u9@x.test')), 'the parent of a logged user is theirs');
    check(FlexicontentDiscussionSubscriptions::answersSubscriber((object) array('user_id' => 0, 'email' => 'Ann@x.test'), (object) array('user_id' => 0, 'email' => 'ann@X.test')), 'the parent of a guest is theirs by the address');
    check(!FlexicontentDiscussionSubscriptions::answersSubscriber((object) array('user_id' => 0, 'email' => ''), (object) array('user_id' => 0, 'email' => '')), 'no address: not theirs');
    check(!FlexicontentDiscussionSubscriptions::answersSubscriber(null, (object) array('user_id' => 9, 'email' => 'a')), 'a comment that answers nobody');
    $url = FlexicontentDiscussionSubscriptions::unsubscribeUrl(str_repeat('a', 32), 'ru-RU');
    has($url, 'extfunc=dcUnsubscribe&format=raw&s=' . str_repeat('a', 32) . '&lang=ru-RU', 'the link of the emails');
    hasNot($url, 'index.php', 'the link has no index.php');
    has(FlexicontentDiscussionSubscriptions::confirmUrl(str_repeat('a', 32)), 'extfunc=dcConfirm&format=raw&s=' . str_repeat('a', 32), 'the link of the confirmation email');

    // The address of a guest: stored, but not confirmed. $stored: the row of this address
    $stored = null;
    $db->handler = function ($q) use (&$stored) {
        if (strpos($q, 'SELECT id, token, user_id') !== false || strpos($q, 'SELECT * FROM #__flexicontent_comments_subscriptions') !== false) return $stored ? array($stored) : array();
        return array();
    };
    $request = function () use ($db) { $db->inserted = array(); $db->log = array(); return FlexicontentDiscussionSubscriptions::request(7, 42, ' Ann@X.test '); };
    $token = $request();
    check(preg_match('/^[0-9a-f]{32}$/', $token) === 1 && count($db->inserted) === 1 && $db->inserted[0][1]->confirmed === 0 && $db->inserted[0][1]->user_id === 0
        && $db->inserted[0][1]->email === 'ann@x.test', 'the request of a guest is stored as not confirmed');
    has(implode("\n", $db->log), 'DELETE FROM #__flexicontent_comments_subscriptions WHERE confirmed = 0 AND created < ', 'old requests that nobody confirmed are forgotten');
    $stored = (object) array('id' => 3, 'token' => str_repeat('c', 32), 'user_id' => 0, 'confirmed' => 0, 'created' => '2026-12-07 10:00:01');
    check($request() === '' && !$db->inserted, 'the same request again within a day sends nothing');
    $stored->created = '2026-12-05 10:00:00';
    check($request() === str_repeat('c', 32) && !$db->inserted, 'a day later the email is sent again, with the same link');
    $stored->confirmed = 1;
    check($request() === '', 'a confirmed address is not asked again');
    check(FlexicontentDiscussionSubscriptions::request(7, 42, 'not an email') === '', 'a bad address is not asked');
    $stored->confirmed = 0;
    $stored->created = '2026-11-30 09:59:59';
    $db->log = array();
    check(FlexicontentDiscussionSubscriptions::confirm(str_repeat('c', 32)) === false && strpos(implode("\n", $db->log), 'UPDATE') === false, 'a link that is older than a week confirms nothing');
    $stored->confirmed = 1;
    check(FlexicontentDiscussionSubscriptions::confirm(str_repeat('c', 32)) === true, 'a confirmed subscription stays confirmed, also when its request is old');
    $stored->confirmed = 0;
    $stored->created = '2026-11-30 10:00:01';
    $db->log = array();
    check(FlexicontentDiscussionSubscriptions::confirm(str_repeat('c', 32)) === true, 'the link confirms');
    has(implode("\n", $db->log), 'SET confirmed = 1 WHERE id = 3', 'only this subscription is confirmed');
    check(FlexicontentDiscussionSubscriptions::confirm('nonsense') === false, 'a link that is not valid confirms nothing');
    $db->handler = function ($q) { return array(); };

    // The limit for guests, and the email that asks to confirm
    final class flexicontent_security {
        public static $calls = array(), $error = null;
        public static function consumeMailAttempt($scope, $limit = 5, $window = 900) { self::$calls[] = array($scope, $limit); if (self::$error) throw self::$error; }
        public static function consumeMailQuota($scope, $limit = 5, $window = 900) { self::consumeMailAttempt($scope, $limit, $window); }
        public static function consumeAddressQuota($scope, $email, $limit, $window) { self::consumeMailAttempt($scope . ':' . $email, $limit); }
    }
    final class TestDiscussion extends FlexicontentDiscussion {
        public static function may() { return static::guestMayPost(); }
        public static function ask($field, $item, $email) { static::requestGuestSubscription($field, $item, 42, $email); }
    }
    check(TestDiscussion::may() && flexicontent_security::$calls === array(array('discussion-post', 30)), 'the comments of guests are counted');
    flexicontent_security::$error = new \RuntimeException('Too many', 429);
    check(TestDiscussion::may() === false, 'too many comments of guests are refused');
    \Joomla\CMS\Log\Log::$messages = array();
    flexicontent_security::$error = new \RuntimeException('Not writable', 503);
    check(TestDiscussion::may() === true && count(\Joomla\CMS\Log\Log::$messages) === 1, 'comments still work when the counter cannot be stored');
    $errors = array();
    flexicontent_security::$error = new \RuntimeException('Too many', 429);
    $app->user = new UserDouble(0);
    $db->inserted = array();
    check(FlexicontentDiscussion::post(field(array('dc_submit_by' => 1)), $item, new UserDouble(0), array('text' => 'Hi', 'name' => 'A', 'email' => 'a@x.test'), $errors) === null
        && $errors === array('FLEXI_DC_ERR_TOO_MANY') && !$db->inserted, 'the visitor is told, nothing is stored');

    // The emails: a reply for the subscriber whose comment is answered, a new comment for the others
    require JPATH_ROOT . '/admin/helpers/discussion/notifier.php';

    final class TestNotifier extends FlexicontentDiscussionNotifier {
        public static $mail = true, $sent = array();
        protected static function mailAvailable() { return static::$mail; }
        protected static function canRead($user_id, $item, $field) { return true; }
        protected static function getItemUrl($item) { return 'https://x.test/item-' . $item->id; }
        protected static function formatDate($value) { return 'D:' . $value; }
        protected static function sendMail($type, $email, array $data, $language, array $context) { static::$sent[] = array($type, $email, $data, $language, $context); return true; }
    }

    $new  = (object) array('id' => 30, 'field_id' => 7, 'content_id' => 42, 'parent_id' => 20, 'user_id' => 11, 'name' => 'Carl', 'author_name' => 'Carl', 'email' => 'carl@x.test',
        'text' => 'I agree', 'language' => 'en-GB', 'state' => 1, 'approved' => 1, 'is_official' => 0, 'submit_date' => '2026-12-09 10:00:00');
    $parent = (object) array('id' => 20, 'parent_id' => 0, 'state' => 1, 'approved' => 1, 'user_id' => 9, 'name' => 'Nine', 'author_name' => 'Nine', 'email' => 'u9@x.test', 'text' => 'Which battery is better?');
    $subs = array(
        (object) array('id' => 1, 'user_id' => 9, 'email' => 'u9@x.test', 'token' => str_repeat('a', 32)),
        (object) array('id' => 2, 'user_id' => 0, 'email' => 'bob@x.test', 'token' => str_repeat('b', 32)),
        (object) array('id' => 3, 'user_id' => 11, 'email' => 'carl@x.test', 'token' => str_repeat('c', 32)),
    );
    $db->handler = function ($q) use ($subs, $parent) {
        if (strpos($q, 'FROM #__flexicontent_comments_subscriptions') !== false) return $subs;
        if (strpos($q, 'c.id = 20') !== false) return array($parent);
        return array();
    };
    $sub_field = field(array('dc_subscribe' => 1));
    TestNotifier::$sent = array();
    check(TestNotifier::notifySubscribers($new, $sub_field, $item) === 2, 'two subscribers are told: the author of the comment is not');
    check(array_column(TestNotifier::$sent, 1) === array('u9@x.test', 'bob@x.test'), 'each subscriber gets their own email');
    check(array_column(TestNotifier::$sent, 0) === array('discussion_subscriber_reply', 'discussion_subscriber_new'), 'the subscriber who is answered gets the reply email, the other the new comment email');
    $mail = TestNotifier::$sent[0][2];
    check($mail['author_name'] === 'Carl' && $mail['parent_text'] === 'Which battery is better?' && $mail['item_title'] === 'Phone' && $mail['comment_text'] === 'I agree', 'the data of the comment');
    check($mail['comment_url'] === 'https://x.test/item-42#fcdc-c-30', 'the link to the comment');
    has($mail['unsubscribe_url'], 's=' . str_repeat('a', 32), 'the link of the subscriber stops their own subscription');
    hasNot(TestNotifier::$sent[1][2]['unsubscribe_url'], str_repeat('a', 32), 'the other subscriber has another link');
    check(!array_diff(array_keys($mail), FlexicontentDiscussionNotifier::getSubscriberTags()), 'the data has only the tags of the template');
    check(!array_diff(FlexicontentDiscussionNotifier::getSubscriberTags(), array_keys($mail)), 'every tag of the template has its data');

    TestNotifier::$sent = array();
    check(TestNotifier::notifySubscribers($new, field(array('dc_subscribe' => 0)), $item) === 0 && !TestNotifier::$sent, 'the option No: nobody is told');
    $pending = clone $new; $pending->approved = 0;
    check(TestNotifier::notifySubscribers($pending, $sub_field, $item) === 0 && !TestNotifier::$sent, 'a comment that waits for approval tells nobody');
    $trashed = clone $new; $trashed->state = -2;
    check(TestNotifier::notifySubscribers($trashed, $sub_field, $item) === 0 && !TestNotifier::$sent, 'a trashed comment tells nobody');
    foreach (array('approved' => 0, 'state' => -2, 'parent_id' => 21) as $name => $value) {
        $was = $parent->$name; $parent->$name = $value;
        check(TestNotifier::notifySubscribers($new, $sub_field, $item) === 0 && !TestNotifier::$sent, "a reply that is not displayed because of the $name of the comment above it tells nobody");
        $parent->$name = $was;
    }
    $parent->parent_id = 20;
    check(!FlexicontentDiscussion::isDisplayed($new), 'a circle of comments ends');
    $parent->parent_id = 0;
    check(FlexicontentDiscussion::isDisplayed($new), 'a restored thread is displayed again');
    TestNotifier::$mail = false;
    check(TestNotifier::notifySubscribers($new, $sub_field, $item) === 0, 'without the mail templates nothing is sent');
    TestNotifier::$mail = true;

    // The confirmation email: only the site, the content and the link, nothing that the visitor wrote
    TestNotifier::$sent = array();
    check(TestNotifier::sendConfirmation('ann@x.test', str_repeat('d', 32), $sub_field, $item) === true, 'the confirmation email is sent');
    list($type, $to, $mail) = TestNotifier::$sent[0];
    check($type === 'discussion_subscriber_confirm' && $to === 'ann@x.test', 'it goes to the address of the guest');
    check(array_keys($mail) === FlexicontentDiscussionNotifier::getConfirmTags(), 'it has the tags of its template');
    check(!array_filter(array_keys($mail), function ($tag) { return strpos($tag, 'author') !== false || strpos($tag, 'comment') !== false || strpos($tag, 'parent') !== false; }), 'it has no text of a visitor');
    has($mail['confirm_url'], 'extfunc=dcConfirm&format=raw&s=' . str_repeat('d', 32), 'it has the link');
    TestNotifier::$mail = false;
    check(TestNotifier::sendConfirmation('ann@x.test', str_repeat('d', 32), $sub_field, $item) === false, 'without the mail templates it is not sent');
    TestNotifier::$mail = true;

    // An email that could not be sent leaves no request behind
    flexicontent_security::$error = new \RuntimeException('Too many', 429);
    $db->log = array(); $first = true;
    $db->handler = function ($q) use (&$first) {
        if (strpos($q, 'SELECT * FROM #__flexicontent_comments_subscriptions') !== false) return array((object) array('id' => 8));
        return strpos($q, 'COUNT(*)') !== false ? array((object) array('n' => 0)) : array();
    };
    TestDiscussion::ask($sub_field, $item, 'ann@x.test');
    has(implode("\n", $db->log), 'DELETE FROM #__flexicontent_comments_subscriptions WHERE id = 8', 'without the email the request is removed');

    // Sent: counted for the connection, the site and the address
    flexicontent_security::$error = null; flexicontent_security::$calls = array(); TestNotifier::$sent = array(); $db->log = array();
    TestDiscussion::ask($sub_field, $item, 'ann@x.test');
    check(flexicontent_security::$calls === array(array('discussion-confirm', 5), array('discussion-confirm:ann@x.test', 3)), 'the email is counted, also by address');

    // The two pages of the links have their texts, a new and an upgraded site have the same column
    $texts = parse_ini_file(JPATH_ROOT . '/plugins/flexicontent_fields/discussion/en-GB.plg_flexicontent_fields_discussion.ini');
    foreach (array('UNSUB', 'CONFIRM') as $page) foreach (array('ASK', 'BUTTON', 'DONE', 'NOT_FOUND') as $key) check(!empty($texts['FLEXI_DC_' . $page . '_' . $key]), "the page has the text FLEXI_DC_{$page}_$key");
    check(!empty($texts['FLEXI_DC_ERR_TOO_MANY']) && !empty($texts['FLEXI_DC_MSG_CONFIRM_EMAIL']), 'the form has its texts');
    $texts = parse_ini_file(JPATH_ROOT . '/admin/language/en-GB/en-GB.com_flexicontent.ini');
    preg_match_all('/\{([A-Z_]+)\}/', ($texts['FLEXI_NF_MAIL_SUBJECT_DISCUSSION_SUBSCRIBER_CONFIRM'] ?? '') . ($texts['FLEXI_NF_MAIL_BODY_DISCUSSION_SUBSCRIBER_CONFIRM'] ?? ''), $tags);
    check(in_array('CONFIRM_URL', $tags[1], true) && !array_diff(array_map('strtolower', $tags[1]), FlexicontentDiscussionNotifier::getConfirmTags()), 'the default email uses its own tags');
    $installer = file_get_contents(JPATH_ROOT . '/script.php');
    has(file_get_contents(JPATH_ROOT . '/admin/installation/install.mysql.utf8.sql'), "`confirmed` tinyint(1) NOT NULL DEFAULT '1'", 'the column on a new site');
    check(substr_count($installer, "`confirmed` tinyint(1) NOT NULL DEFAULT '1'") === 2, 'the column on an upgraded site, with and without the table');
    flexicontent_security::$error = null;

    // A failure never reaches the caller
    $db->handler = function ($q) { throw new \RuntimeException('database is gone'); };
    \Joomla\CMS\Log\Log::$messages = array();
    check(TestNotifier::notifySubscribers($new, $sub_field, $item) === 0 && count(\Joomla\CMS\Log\Log::$messages) === 1, 'an error is logged and does not stop the caller');
    $db->handler = function ($q) { return array(); };



    /* *** Demo page for the browser check of the script *** */

    $i = array_search('--html', $argv);

    if ($i !== false && !empty($argv[$i + 1]))
    {
        $app->user = new UserDouble(8, true);
        // The canned rows again (the checks of the votes and of the reactions replaced the handler)
        $db->handler = function ($q) use (&$threads, &$replies) {
            if (strpos($q, 'c.parent_id = 0') !== false && strpos($q, 'COUNT(*)') === false) return $threads;
            if (strpos($q, 'c.parent_id > 0') !== false) return $replies;
            if (strpos($q, 'COUNT(*)') !== false && strpos($q, 'GROUP BY') === false) return array((object) array('n' => count($threads)));
            return array();
        };
        $threads = array(
            comment(1, array('text' => "Does it work with the old charger?\nThanks!", 'likes' => 3, 'author_name' => 'Anna')),
            comment(2, array('text' => 'Is there a black version? https://example.com', 'author_name' => 'Boris', 'approved' => 0, 'user_id' => 8)),
        );
        $replies = array(
            comment(21, array('parent_id' => 1, 'thread_id' => 1, 'depth' => 1, 'user_id' => 5, 'author_name' => 'Phone Shop', 'is_official' => 1, 'text' => 'Yes, every USB-C charger works.', 'likes' => 5)),
            comment(22, array('parent_id' => 1, 'thread_id' => 1, 'depth' => 1, 'author_name' => 'Ivan', 'text' => "Anna:\n> Does it work with the old charger?\n> Thanks!\n\nMine works too.", 'dislikes' => 1)),
        );
        $q = field(array('dc_mode' => 'questions', 'dc_official_label' => 'Seller', 'dc_submit_by' => 1));
        $q->id = 8;
        $rq = new FlexicontentDiscussionRenderer($q, $item);

        $threads = array(comment(3, array('text' => 'Great phone, battery lasts two days.', 'author_name' => 'Olga', 'likes' => 2, 'attribs' => '{"reactions":{"love":3,"haha":1}}')));
        $replies = array(
            comment(31, array('parent_id' => 3, 'thread_id' => 3, 'depth' => 1, 'author_name' => 'Pavel', 'text' => 'Agree!')),
            comment(32, array('parent_id' => 31, 'thread_id' => 3, 'depth' => 2, 'author_name' => 'Olga', 'text' => 'Thanks')),
        );
        // FCDC_ICONS=hc php tests/discussion-field.php --html F: the demo page with another icon set of the reactions
        $c  = field(array('dc_submit_by' => 1, 'dc_reactions_icons' => getenv('FCDC_ICONS') ?: 'flat'));
        $rc = new FlexicontentDiscussionRenderer($c, $item);

        $data = function ($r) { return htmlspecialchars(json_encode($r->scriptData()), ENT_QUOTES, 'UTF-8'); };
        $comments_box = '<div class="fcdc fcdc-mode-comments" id="fcdc_7_42" data-fcdc="' . $data($rc) . '" data-placement="inline">'
            . $rc->trigger(3, 'fcdc_7_42_box') . '<div id="fcdc_7_42_box">' . $rc->box(3) . '</div></div>';

        $threads = array(comment(1, array('text' => 'Does it work with the old charger?', 'author_name' => 'Anna')));
        $replies = array(comment(21, array('parent_id' => 1, 'thread_id' => 1, 'depth' => 1, 'user_id' => 5, 'author_name' => 'Phone Shop', 'is_official' => 1, 'text' => 'Yes.')));
        $modal_box = $rq->box(2);

        $questions_trigger = '<div class="fcdc fcdc-mode-questions" data-fcdc="' . $data($rq) . '" data-placement="modal">' . $rq->trigger(2) . '</div>';

        file_put_contents($argv[$i + 1], json_encode(array('comments' => $comments_box, 'questions' => $questions_trigger, 'modal' => $modal_box,
            'reply' => $rc->comment(comment(99, array('parent_id' => 31, 'thread_id' => 3, 'depth' => 2, 'author_name' => 'Me', 'text' => 'New reply', 'user_id' => 8)), 2),
            'thread' => $rc->thread(comment(98, array('author_name' => 'Me', 'text' => 'New comment', 'user_id' => 8)), array()))));
    }

    if ($failures)
    {
        fwrite(STDERR, count($failures) . ' of ' . $checks . " checks failed:\n - " . implode("\n - ", $failures) . "\n");
        exit(1);
    }

    echo $checks . " checks passed\n";
}
