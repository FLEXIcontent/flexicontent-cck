<?php
/**
 * Moderation of the comments / questions: the email notifications about the comments of the visitors,
 * the counters of the dashboard buttons, and the language strings of the reply form, of the dashboard and of the options.
 * Runs the real notifier and dashboard helper with doubles of Joomla and of the database, no bootstrap.
 *
 *   php tests/discussion-moderation.php
 */
namespace Joomla\CMS {
    final class Factory {
        public static $app, $db;
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($service) { return Factory::$db; } }; }
        public static function getDate($when = 'now') {
            return new class($when) {
                private $when;
                public function __construct($when) { $this->when = $when; }
                public function setTimezone($tz) { return $this; }
                public function format($f, $local = false) { return 'DATE(' . $this->when . ')'; }
                public function toSql() { return '2026-12-08 10:00:00'; }
            };
        }
    }
}
namespace Joomla\CMS\Language {
    final class Text {
        public static function _($key) { return $key; }
        public static function sprintf($key, ...$args) { return $key . '(' . implode(',', $args) . ')'; }
        public static function plural($key, $n) { return $key . '[' . $n . ']'; }
    }
}
namespace Joomla\CMS\Log {
    final class Log { const WARNING = 4; public static $messages = array(); public static function add($m, $p = 0, $c = '') { self::$messages[] = $m; } }
}
namespace Joomla\CMS\Uri {
    final class Uri {
        public static function root($pathonly = false) { return 'https://example.test/'; }
        public static function getInstance() { return new self; }
        public function toString($parts = array()) { return 'https://example.test'; }
    }
}
namespace Joomla\CMS\Router {
    // The emails are also sent from the administrator, only link() gives the address of the site there
    final class Route {
        public static function _($url) { return '/administrator/' . $url; }
        public static function link($client, $url, $xhtml = true) { return ($client === 'site' ? '/' : '/administrator/') . str_replace('index.php?', 'sef?', $xhtml ? str_replace('&', '&amp;', $url) : $url); }
    }
}
namespace Joomla\CMS\Component {
    final class ComponentHelper {
        public static function getParams($option) { return new \ParamsDouble(array('site' => 'en-GB')); }
    }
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

    $checks = 0; $failures = array();
    function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }
    function has($html, $needle, $label) { check(strpos($html, $needle) !== false, $label . ' (missing: ' . $needle . ')'); }
    function hasNot($html, $needle, $label) { check(strpos($html, $needle) === false, $label . ' (found: ' . $needle . ')'); }

    final class flexicontent_html { public static function icon($icon, $class = '') { return '<span class="' . $icon . ' ' . $class . '"></span>'; } }

    final class ParamsDouble {
        private $data;
        public function __construct(array $data = array()) { $this->data = $data; }
        public function get($key, $default = null) { return array_key_exists($key, $this->data) ? $this->data[$key] : $default; }
    }

    // Query builder double: the query is a string
    final class QueryDouble {
        public $parts = array();
        public function __call($name, $args) { $this->parts[] = $name . ':' . implode(' ', array_map('strval', $args)); return $this; }
        public function __toString() { return implode("\n", $this->parts); }
    }

    // Database double: the users of the recipients (listed users, members of groups)
    final class DbDouble {
        public $query = '', $queries = array();
        public function getQuery($new = false) { return new QueryDouble; }
        public function quote($v) { return "'" . addslashes((string) $v) . "'"; }
        public function quoteName($n, $as = null) { return $n; }
        public function setQuery($q) { $this->query = (string) $q; $this->queries[] = $this->query; return $this; }
        public function loadColumn() {
            if (strpos($this->query, 'user_usergroup_map') !== false) return array('moderator@example.test', 'Writer@Example.test');
            return array('admin@example.test', 'not an email');
        }
        public function loadResult() { return null; }
    }
    final class LanguageDouble { public $loaded = array(); public function load($n, $p = '', $l = null, $r = false) { $this->loaded[] = $n; return true; } }
    final class AppDouble {
        public $language;
        public function __construct() { $this->language = new LanguageDouble; }
        public function get($key, $default = null) { return $key === 'sitename' ? 'Shop' : $default; }
        public function getLanguage() { return $this->language; }
    }

    Factory::$app = new AppDouble;
    Factory::$db  = new DbDouble;

    require JPATH_ROOT . '/admin/helpers/discussion/notifier.php';


    /**
     * When the comments are notified
     */
    $off = new ParamsDouble(array());
    $on  = new ParamsDouble(array('enable_discussion_notifications' => 1));

    check(!FlexicontentDiscussionNotifier::shouldNotify($off, false, false), 'disabled notifications send nothing');
    check(FlexicontentDiscussionNotifier::shouldNotify($on, false, true), 'a new comment is notified by default');
    check(FlexicontentDiscussionNotifier::shouldNotify($on, true, true), 'a reply is notified by default');
    check(!FlexicontentDiscussionNotifier::shouldNotify(new ParamsDouble(array('enable_discussion_notifications' => 1, 'dc_notify_new' => 0)), false, false),
        'new comments can be left out');
    check(FlexicontentDiscussionNotifier::shouldNotify(new ParamsDouble(array('enable_discussion_notifications' => 1, 'dc_notify_new' => 0)), true, false),
        'replies are still notified without the new comments');
    check(!FlexicontentDiscussionNotifier::shouldNotify(new ParamsDouble(array('enable_discussion_notifications' => 1, 'dc_notify_replies' => 0)), true, false),
        'replies can be left out');
    $pending = new ParamsDouble(array('enable_discussion_notifications' => 1, 'dc_notify_scope' => 1));
    check(!FlexicontentDiscussionNotifier::shouldNotify($pending, false, true), 'only waiting comments: a published comment is not notified');
    check(FlexicontentDiscussionNotifier::shouldNotify($pending, false, false), 'only waiting comments: a waiting comment is notified');
    check(!FlexicontentReviewNotifier::shouldNotify($on, false, false), 'the comment options do not enable the review notifications');

    check(FlexicontentDiscussionNotifier::getType(false) === 'discussion_new', 'a comment uses the template of the new comments');
    check(FlexicontentDiscussionNotifier::getType(true) === 'discussion_reply', 'a reply uses the template of the replies');


    /**
     * Recipients: listed users and members of groups, valid addresses once, never the author of the comment
     */
    $params = new ParamsDouble(array('userlist_notify_discussion' => '115, editor', 'usergrps_notify_discussion' => array('8', 'x')));
    $db = Factory::$db;
    $db->queries = array();
    $recipients = FlexicontentDiscussionNotifier::getCommentRecipients($params, 'writer@example.test');

    check($recipients === array('admin@example.test', 'moderator@example.test'), 'the recipients are valid, without the author: ' . implode(',', $recipients));
    has(implode("\n", $db->queries), "id IN (115)", 'a listed user id is used');
    has(implode("\n", $db->queries), "username IN ('editor')", 'a listed username is used');
    has(implode("\n", $db->queries), 'm.group_id IN (8)', 'the groups of the comment options are used, as integers');

    $db->queries = array();
    FlexicontentReviewNotifier::getRecipients(new ParamsDouble(array('userlist_notify_review' => '7')));
    has(implode("\n", $db->queries), 'id IN (7)', 'the reviews keep their own recipients');


    /**
     * The data of the email
     */
    $comment = (object) array('id' => 55, 'parent_id' => 50, 'text' => 'Yes, <b>it is</b>.', 'approved' => 0, 'language' => 'en-GB',
        'submit_date' => '2026-12-08 09:00:00', 'name' => 'Guest Bob', 'email' => 'bob@example.test', 'is_official' => 1);
    $parent  = (object) array('id' => 50, 'author_name' => 'Anna', 'text' => 'Is it waterproof?');
    $item    = (object) array('id' => 42, 'title' => 'Phone', 'alias' => 'phone', 'catid' => 3, 'language' => '*', 'created_by' => 5, 'type_id' => 2);
    $guest   = (object) array('id' => 0, 'name' => '', 'username' => '');

    $data = FlexicontentDiscussionNotifier::getCommentData($comment, $parent, $item, $guest, 'Questions', true,
        new ParamsDouble(array('text_notify_discussion' => 'Please answer soon')));

    $keys = array_keys($data);
    sort($keys);
    $tags = FlexicontentDiscussionNotifier::getTags();
    sort($tags);
    check($keys === $tags, 'the email supplies every tag of the template, and only them');
    check($data['comment_kind'] === 'FLEXI_NF_DC_KIND_ANSWER', 'a reply in the questions mode is an answer');
    check($data['comment_status'] === 'FLEXI_NF_REVIEW_STATUS_PENDING', 'a waiting comment is told so');
    check($data['author_name'] === 'Guest Bob' && $data['author_username'] === 'FLEXI_NF_BY_GUEST', 'a guest is named by the name that they entered');
    check($data['parent_author'] === 'Anna' && $data['parent_text'] === 'Is it waterproof?', 'the replied question is in the email');
    check($data['comment_text'] === 'Yes, <b>it is</b>.', 'the text is passed as it is, the mail template escapes it');
    $N = 'FlexicontentDiscussionNotifier';
    $long = "Ой, да ладно ))\nЭто неизбежно. Искусственный интеллект - это не просто какой-то тренд. Это веха в истории человечества.";
    $quote = $N::quoteText($long);
    check(strpos($quote, "\n") === false, 'the quote of the replied comment is on one line');
    check(mb_strlen($quote) <= 91 && mb_substr($quote, -1) === '…', 'a long replied comment is cut, with an ellipsis');
    check($quote === 'Ой, да ладно )) Это неизбежно. Искусственный интеллект - это не просто какой-то тренд…', 'cut at a word: ' . $quote);
    check($N::quoteText("  short\n text ") === 'short text', 'a short text is kept');
    $lang = parse_ini_file(JPATH_ROOT . '/admin/language/en-GB/en-GB.com_flexicontent.ini');
    check(strpos($lang['FLEXI_NF_MAIL_BODY_DISCUSSION_REPLY'], "In reply to: {PARENT_AUTHOR}, «{PARENT_TEXT}»\\n\\n{COMMENT_TEXT}") !== false, 'the replied comment is a line of the header, the reply is the text');
    check($data['comment_url'] === $data['item_url'] . '#fcdc-c-55', 'the comment is linked on the page of the item');
    check(strpos($data['item_url'], 'https://example.test/') === 0, 'the item address is absolute');
    check(strpos($data['item_url'], '/administrator') === false && strpos($data['item_url'], '&amp;') === false, 'the item address is of the site, also from the administrator: ' . $data['item_url']);
    check($data['comment_url_be'] === 'https://example.test/administrator/index.php?option=com_flexicontent&task=discussions.edit&view=discussion&id=55',
        'the comment can be moderated in the backend');
    check(strpos($data['comments_url_be'], 'filter_approved=0') !== false, 'the list of the waiting comments is linked');
    check($data['notify_text'] === 'Please answer soon' && $data['field_label'] === 'Questions' && $data['comment_date'] === 'DATE(2026-12-08 09:00:00) UTC',
        'extra text, field and date are in the email');

    check(FlexicontentDiscussionNotifier::getKind((object) array('parent_id' => 0), true) === 'FLEXI_NF_DC_KIND_QUESTION', 'a top comment in the questions mode is a question');
    check(FlexicontentDiscussionNotifier::getKind((object) array('parent_id' => 0), false) === 'FLEXI_NF_DC_KIND_COMMENT', 'a top comment is a comment');
    check(FlexicontentDiscussionNotifier::getKind((object) array('parent_id' => 3), false) === 'FLEXI_NF_DC_KIND_REPLY', 'a reply is a reply');

    $context = FlexicontentDiscussionNotifier::getCommentConditionContext($comment, $item, $guest, 7, true);
    check($context === array('catid' => 3, 'lang' => $context['lang'], 'type_id' => 2, 'item_id' => 42, 'author_id' => 5, 'editor_id' => 0,
        'field_id' => 7, 'approved' => 0, 'guest' => 1, 'reply' => 1, 'questions' => 1, 'official' => 1), 'the conditions of the template have the values of the comment');

    // Without the mail templates of Joomla nothing is sent, and the saving of the comment is not disturbed
    Joomla\CMS\Log\Log::$messages = array();
    check(FlexicontentDiscussionNotifier::notifyComment($comment, (object) array('id' => 7, 'label' => 'Q'), $item, $guest, $on) === null, 'without mail templates nothing is sent');
    check(FlexicontentDiscussionNotifier::notifyComment($comment, (object) array('id' => 7, 'label' => 'Q'), $item, $guest, $off) === null, 'disabled: nothing is sent');
    check(!Joomla\CMS\Log\Log::$messages, 'no failure is logged');


    /**
     * The mail templates: created with the others, they have the tags of the notifier
     */
    $definitions = FlexicontentHelperNotificationMail::getDefinitions();

    foreach (array('discussion_new' => 'DISCUSSION_NEW', 'discussion_reply' => 'DISCUSSION_REPLY') as $type => $suffix)
    {
        check(isset($definitions[$type]), "the template $type is defined");
        check(($definitions[$type]['template_id'] ?? '') === 'com_flexicontent.notification.' . $type, "the template $type has its id");
        check(($definitions[$type]['tags'] ?? null) === FlexicontentDiscussionNotifier::getTags(), "the template $type has the tags of the notifier");
        check(($definitions[$type]['subject'] ?? '') === 'FLEXI_NF_MAIL_SUBJECT_' . $suffix, "the template $type has its subject");
    }

    check(isset($definitions['review_new'], $definitions['review_updated'], $definitions['new']), 'the other templates are kept');

    // The emails to the commenters (the subscribe checkbox): their own templates and tags
    foreach (array('discussion_subscriber_reply' => 'DISCUSSION_SUBSCRIBER_REPLY', 'discussion_subscriber_new' => 'DISCUSSION_SUBSCRIBER_NEW') as $type => $suffix)
    {
        check(($definitions[$type]['template_id'] ?? '') === 'com_flexicontent.notification.' . $type, "the template $type has its id");
        check(($definitions[$type]['tags'] ?? null) === FlexicontentDiscussionNotifier::getSubscriberTags(), "the template $type has the tags of the commenter emails");
        check(($definitions[$type]['subject'] ?? '') === 'FLEXI_NF_MAIL_SUBJECT_' . $suffix && ($definitions[$type]['body'] ?? '') === 'FLEXI_NF_MAIL_BODY_' . $suffix, "the template $type has its subject and body");
    }
    check(in_array('unsubscribe_url', FlexicontentDiscussionNotifier::getSubscriberTags(), true), 'the commenter emails can link to stop the notifications');
    check(!array_intersect(array('author_email', 'comment_url_be', 'comments_url_be', 'comment_status'), FlexicontentDiscussionNotifier::getSubscriberTags()), 'the commenter emails have no private data or links of the administrator');


    /**
     * Dashboard: a counter on the buttons with something to moderate
     */
    require JPATH_ROOT . '/admin/helpers/dashboard.php';

    $counts = FlexicontentDashboard::getCounts(array('pending' => 2, 'revised' => 1, 'reviews' => 0, 'discussions' => 4, 'draft' => 9), true, true);

    check($counts['items'][0] === 3, 'the items counter is the pending and the revised items');
    check($counts['items'][1] === 'FLEXI_DASH_COUNT_ITEMS(2,1)', 'the items counter tells what waits');
    check($counts['reviews'][0] === 0 && $counts['discussions'][0] === 4, 'the reviews and the comments are counted');
    check(!isset(FlexicontentDashboard::getCounts(array('discussions' => 4), true, false)['discussions']), 'hidden comments are not counted');

    $layout = array('blocks' => array(array('id' => 'b1', 'w' => 6, 'title' => 'Content', 'tk' => '', 'btns' => array(
        array('k' => 'items', 't' => '', 'na' => 0),
        array('k' => 'reviews', 't' => '', 'na' => 0),
        array('k' => 'discussions', 't' => '', 'na' => 0),
    ))));
    $registry = array(
        'items'       => array('title' => 'Items', 'icon' => 'icon-file-alt', 'link' => 'index.php?option=com_flexicontent&view=items', 'avail' => true,
            'add' => array('link' => 'index.php?new', 'title' => 'New item'), 'count' => 3, 'count_title' => 'Waiting <now>'),
        'reviews'     => array('title' => 'Reviews', 'icon' => 'icon-fc-review', 'link' => 'index.php?option=com_flexicontent&view=reviews', 'avail' => true),
        'discussions' => array('title' => 'Comments', 'icon' => 'icon-comments-2', 'link' => 'index.php?option=com_flexicontent&view=discussions', 'avail' => true,
            'count' => 1500, 'count_title' => 'Waiting for approval'),
    );
    $html = FlexicontentDashboard::render($layout, $registry);

    has($html, '<span class="fc-board-count badge rounded-pill" title="Waiting &lt;now&gt;">3<span class="visually-hidden"> Waiting &lt;now&gt;</span></span></a></li>',
        'the counter of a button with a "+" link is in its main link, escaped');
    has($html, '>999+<', 'a large counter is shortened');
    check(substr_count($html, 'fc-board-count') === 2, 'a button without anything to moderate has no counter');

    // The registry takes the counters, only the positive ones
    $perms = (object) array('CanCats' => 0, 'CanFiles' => 0, 'CanComments' => 0, 'JComments_Installed' => 0, 'CanTypes' => 0, 'CanFields' => 0,
        'CanTags' => 0, 'CanTemplates' => 0, 'CanIndex' => 0, 'CanStats' => 0, 'CanAuthors' => 0, 'CanGroups' => 0, 'CanImport' => 0, 'CanPlugins' => 0, 'CanReviews' => 0);
    $user  = new class { public function authorise($a, $b = null) { return false; } };
    $reg   = FlexicontentDashboard::getRegistry($perms, new ParamsDouble(array()), $user, true, array('items' => array(2, 'two'), 'reviews' => array(0, 'none')));
    check(($reg['items']['count'] ?? 0) === 2 && ($reg['items']['count_title'] ?? '') === 'two', 'the registry has the counter of the items');
    check(!isset($reg['reviews']['count']), 'no counter without anything to moderate');


    /**
     * Language strings of the new texts
     */
    $component = parse_ini_file(JPATH_ROOT . '/admin/language/en-GB/en-GB.com_flexicontent.ini');
    $field     = parse_ini_file(JPATH_ROOT . '/plugins/flexicontent_fields/discussion/en-GB.plg_flexicontent_fields_discussion.ini');

    foreach (array('FLEXI_PENDING_DISCUSSIONS_SLIDER', 'FLEXI_DASH_COUNT_ITEMS', 'FLEXI_DASH_COUNT_UNAPPROVED', 'FLEXI_DISCUSSION_NOTIFICATIONS_CONF',
        'FLEXI_NF_DC_MAIL_TEMPLATES_INFO', 'FLEXI_ENABLE_DISCUSSION_NOTIFICATIONS', 'FLEXI_ENABLE_DISCUSSION_NOTIFICATIONS_DESC', 'FLEXI_NF_DC_NEW',
        'FLEXI_NF_DC_NEW_DESC', 'FLEXI_NF_DC_REPLIES', 'FLEXI_NF_DC_REPLIES_DESC', 'FLEXI_NF_DC_SCOPE', 'FLEXI_NF_DC_SCOPE_DESC', 'FLEXI_NF_DC_SCOPE_ALL',
        'FLEXI_NF_DC_SCOPE_PENDING', 'FLEXI_NF_DC_RECIPIENTS', 'FLEXI_NF_DC_KIND_COMMENT', 'FLEXI_NF_DC_KIND_REPLY', 'FLEXI_NF_DC_KIND_QUESTION',
        'FLEXI_NF_DC_KIND_ANSWER', 'COM_FLEXICONTENT_MAIL_NOTIFICATION_DISCUSSION_NEW_TITLE', 'COM_FLEXICONTENT_MAIL_NOTIFICATION_DISCUSSION_NEW_DESC',
        'COM_FLEXICONTENT_MAIL_NOTIFICATION_DISCUSSION_REPLY_TITLE', 'COM_FLEXICONTENT_MAIL_NOTIFICATION_DISCUSSION_REPLY_DESC',
        'FLEXI_NF_MAIL_SUBJECT_DISCUSSION_NEW', 'FLEXI_NF_MAIL_BODY_DISCUSSION_NEW', 'FLEXI_NF_MAIL_SUBJECT_DISCUSSION_REPLY', 'FLEXI_NF_MAIL_BODY_DISCUSSION_REPLY',
        'COM_FLEXICONTENT_MAIL_NOTIFICATION_DISCUSSION_SUBSCRIBER_REPLY_TITLE', 'COM_FLEXICONTENT_MAIL_NOTIFICATION_DISCUSSION_SUBSCRIBER_REPLY_DESC',
        'COM_FLEXICONTENT_MAIL_NOTIFICATION_DISCUSSION_SUBSCRIBER_NEW_TITLE', 'COM_FLEXICONTENT_MAIL_NOTIFICATION_DISCUSSION_SUBSCRIBER_NEW_DESC',
        'FLEXI_NF_MAIL_SUBJECT_DISCUSSION_SUBSCRIBER_REPLY', 'FLEXI_NF_MAIL_BODY_DISCUSSION_SUBSCRIBER_REPLY',
        'FLEXI_NF_MAIL_SUBJECT_DISCUSSION_SUBSCRIBER_NEW', 'FLEXI_NF_MAIL_BODY_DISCUSSION_SUBSCRIBER_NEW') as $key)
    {
        check(isset($component[$key]) && $component[$key] !== '', "the component has the text $key");
    }

    foreach (array('FLEXI_DC_NEW_REPLY', 'FLEXI_DC_SAVE_AND_REPLY', 'FLEXI_DC_SAVE_AND_REPLY_INFO', 'FLEXI_DC_FORM_PARENT_PENDING', 'FLEXI_DC_ERR_REPLY_FIELD',
        'FLEXI_DC_N_PARENTS_APPROVED', 'FLEXI_DC_N_PARENTS_APPROVED_1', 'FLEXI_DC_REPLY', 'FLEXI_DC_COL_TEXT', 'FLEXI_DC_FORM_REPLY_TO') as $key)
    {
        check(isset($field[$key]) && $field[$key] !== '', "the field has the text $key");
    }

    foreach (array('FLEXI_DC_CFG_SUBSCRIBE', 'FLEXI_DC_CFG_SUBSCRIBE_DESC', 'FLEXI_DC_CFG_SUBSCRIBE_NO', 'FLEXI_DC_CFG_SUBSCRIBE_OFFER', 'FLEXI_DC_CFG_SUBSCRIBE_CHECKED',
        'FLEXI_DC_SUBSCRIBE', 'FLEXI_DC_Q_SUBSCRIBE', 'FLEXI_DC_ERR_SUBSCRIBE_EMAIL', 'FLEXI_DC_QUOTE', 'FLEXI_DC_UNSUB_TITLE', 'FLEXI_DC_UNSUB_ASK', 'FLEXI_DC_UNSUB_BUTTON',
        'FLEXI_DC_UNSUB_DONE', 'FLEXI_DC_UNSUB_NOT_FOUND', 'FLEXI_DC_UNSUB_BACK') as $key)
    {
        check(isset($field[$key]) && $field[$key] !== '', "the field has the text $key");
    }

    // Every tag of the default emails is supplied by the notifier
    foreach (array('FLEXI_NF_MAIL_SUBJECT_DISCUSSION_SUBSCRIBER_REPLY', 'FLEXI_NF_MAIL_BODY_DISCUSSION_SUBSCRIBER_REPLY', 'FLEXI_NF_MAIL_SUBJECT_DISCUSSION_SUBSCRIBER_NEW', 'FLEXI_NF_MAIL_BODY_DISCUSSION_SUBSCRIBER_NEW') as $key)
    {
        preg_match_all('/\{([A-Z_]+)\}/', $component[$key], $m);
        $unknown = array_diff(array_map('strtolower', $m[1]), FlexicontentDiscussionNotifier::getSubscriberTags());
        check(!$unknown, "$key uses only the tags of the commenter emails: " . implode(',', $unknown));
    }

    foreach (array('FLEXI_NF_MAIL_BODY_DISCUSSION_SUBSCRIBER_REPLY', 'FLEXI_NF_MAIL_BODY_DISCUSSION_SUBSCRIBER_NEW') as $key)
    {
        has($component[$key], '{UNSUBSCRIBE_URL}', "$key links to stop the notifications");
    }

    foreach (array('FLEXI_NF_MAIL_SUBJECT_DISCUSSION_NEW', 'FLEXI_NF_MAIL_BODY_DISCUSSION_NEW', 'FLEXI_NF_MAIL_SUBJECT_DISCUSSION_REPLY', 'FLEXI_NF_MAIL_BODY_DISCUSSION_REPLY') as $key)
    {
        preg_match_all('/\{([A-Z_]+)\}/', $component[$key], $m);
        $unknown = array_diff(array_map('strtolower', $m[1]), FlexicontentDiscussionNotifier::getTags());
        check(!$unknown, "$key uses only known tags: " . implode(',', $unknown));
    }

    // The options of the component: the comment notifications and the slider of the dashboard
    $config = file_get_contents(JPATH_ROOT . '/admin/config.xml');
    foreach (array('enable_discussion_notifications', 'dc_notify_new', 'dc_notify_replies', 'dc_notify_scope', 'usergrps_notify_discussion',
        'userlist_notify_discussion', 'dc_nf_send_as_bcc', 'text_notify_discussion') as $name)
    {
        has($config, 'name="' . $name . '"', "the option $name exists");
    }
    has($config, 'checkvals="pending,revised,inprogress,draft,reviews,discussions,version"', 'the comments slider can be disabled');


    echo $failures ? "FAILED:\n - " . implode("\n - ", $failures) . "\n" : '';
    echo "$checks checks " . ($failures ? count($failures) . ' failed' : 'passed') . "\n";
    exit($failures ? 1 : 0);
}
