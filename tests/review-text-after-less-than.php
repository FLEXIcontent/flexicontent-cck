<?php
/** Reviews are plain text: the text after a "<" is kept. Only the HTML version of legacy mail escapes it. */
namespace Joomla\CMS\Component { class ComponentHelper { public static $style = 'html'; public static function getParams($c) { return new class { public function get($k, $d = null) { return $k === 'mail_style' ? ComponentHelper::$style : $d; } }; } } }
namespace Joomla\CMS { class Factory { public static function getApplication() { return new class { public function get($key) { return 'Example'; } }; } } }
namespace Joomla\CMS\Uri { class Uri { public static function root() { return 'https://example.org/'; } } }
namespace Joomla\CMS\Language { class Text { public static function _($key) { return $key; } } }
namespace Joomla\CMS\Mail {
    // The legacy send order, with a custom HTML body and the plain fallback.
    class MailTemplate {
        public function __construct($id, $language) {}
        public $data = [], $html = '';
        protected function replaceTags($text, $tags) {
            foreach ($tags as $key => $value) $text = str_replace('{' . strtoupper($key) . '}', $value, $text);
            return $text;
        }
        public function send() {
            $subject = $this->replaceTags('{REVIEW_TITLE}', $this->data);
            $plain = $this->replaceTags('{REVIEW_TEXT} / {REVIEW_TEXT_OLD}', $this->data);
            $html = $this->replaceTags($this->html, $this->data);
            return [$subject, $plain, $html ?: nl2br($plain, false)];
        }
    }
}
namespace {
use Joomla\CMS\Component\ComponentHelper;
define('_JEXEC', 1);
error_reporting(E_ALL & ~E_DEPRECATED);

function source_method($file, $signature)
{
    $source = file_get_contents(__DIR__ . '/../' . $file);
    $start = strpos($source, $signature);
    if ($start === false) { throw new RuntimeException($signature . ' is missing in ' . $file); }
    $method = ''; $depth = 0;
    foreach (token_get_all('<?php ' . substr($source, $start)) as $token) {
        if (is_array($token) && $token[0] === T_OPEN_TAG) { continue; }
        $method .= is_array($token) ? $token[1] : $token;
        if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $depth++; }
        if ($token === '}' && --$depth === 0) { return $method; }
    }
}
$checks = 0;
function same($name, $got, $want)
{
    global $checks;
    if ($got !== $want) { throw new RuntimeException($name . ': ' . var_export($got, true) . ' instead of ' . var_export($want, true)); }
    $checks++;
}

class flexicontent_html { public static function dataFilter($v, $max = 0, ...$x) { return strip_tags($max ? substr((string) $v, 0, $max) : (string) $v); } }
require __DIR__ . '/../admin/helpers/reviewtranslations.php';
foreach (["I <3 it, smaller than <500 mm", 'if a <b then', "<b>bold</b> & \"quotes\" &amp;", "two\r\nlines\twith a tab ", '台北 😀'] as $text) {
    same('kept as it was written', FlexicontentReviewTranslations::filter($text, 255), $text);
}
same('control characters', FlexicontentReviewTranslations::filter("a\0b\x07c\x7F", 255), 'abc');
same('valid UTF-8', mb_check_encoding(FlexicontentReviewTranslations::filter("a\xE4\xB8b", 255), 'UTF-8'), true);
same('characters, not bytes', FlexicontentReviewTranslations::filter(str_repeat('好', 300), 255), str_repeat('好', 255));
same('not a text', FlexicontentReviewTranslations::filter(['x'], 255), '');

// The form of the manager uses the same filter, Joomla calls it with the value only
$form = simplexml_load_file(__DIR__ . '/../admin/models/forms/review.xml');
foreach (['title', 'text'] as $name) {
    $filter = (string) $form->xpath('//field[@name="' . $name . '"]')[0]['filter'];
    same("filter of the $name in the form", is_callable(explode('::', $filter)) ? call_user_func(explode('::', $filter), 'x <500 mm') : $filter, 'x <500 mm');
}

class PostFixture { public function __construct(public $input) {} }

// What the visitor posts goes through it, unfiltered before
$posted = new class { public function get($name, $default, $type) { return $type === 'raw' ? 'I <3 it' : strip_tags('I <3 it'); } };
foreach (['function storereviewform(', 'function savereviewedit('] as $task) {
    preg_match_all('~^\s*\$(?:title|text)\s*=.*input->get\(.*$~m', source_method('site/controller.php', $task), $lines);
    same("$task title and text", count($lines[0]), 2);
    $run = eval('return function () { ' . implode("\n", $lines[0]) . "\n return [\$title, \$text]; };");
    same("$task posted", $run->call(new PostFixture($posted)), ['I <3 it', 'I <3 it']);
}

// Exercise the real review data builder and the shared legacy renderer from the comment mail change.
require_once __DIR__ . '/../admin/helpers/reviewnotifier.php';
class NotifierFixture extends FlexicontentReviewNotifier {
    protected static function getItemUrl($item) { return 'https://example.org/item'; }
}
class LegacyFixture extends FlexicontentHelperNotificationMail {
    public static function mailer() { return parent::createMailer('review_new', 'en-GB'); }
}
$text = 'if a <b then "small" & <i>literal</i>';
$old = "x <y & 'old'";
$review = (object) ['id' => 4, 'approved' => 1, 'title' => $text, 'text' => $text, 'title_old' => $old, 'text_old' => $old,
    'language' => 'en-GB', 'submit_date' => '', 'average_rating' => 80, 'email' => 'test@example.org', 'name' => 'Guest'];
$data = NotifierFixture::getData($review, (object) ['id' => 9, 'title' => 'Item'], (object) ['id' => 0], 5, ComponentHelper::getParams('com_flexicontent'));
$escaped = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$prior = htmlspecialchars($old, ENT_QUOTES, 'UTF-8');
foreach (['', '<p title="{REVIEW_TITLE_OLD}">{REVIEW_TEXT}</p>'] as $template) {
    $mailer = LegacyFixture::mailer();
    $mailer->data = $data;
    $mailer->html = $template;
    [$subject, $plain, $html] = $mailer->send();
    same('subject', $subject, $text);
    same('plain alternative', $plain, "$text / $old");
    same('HTML part', $html, $template ? '<p title="' . $prior . '">' . $escaped . '</p>' : "$escaped / $prior");
}
echo "$checks review text checks passed\n";
}
