<?php
/**
 * The BBCode of the comments / questions, and whose links are clickable.
 * Runs the real parser and helper classes with doubles of Joomla and of the database, no bootstrap.
 *
 *   php tests/discussion-bbcode.php
 */
namespace Joomla\CMS {
    final class Factory {
        public static $db, $users = array();
        public static function getContainer() {
            return new class {
                public function get($service) {
                    if ($service === 'Joomla\CMS\User\UserFactoryInterface') {
                        return new class { public function loadUserById($id) { return Factory::$users[$id]; } };
                    }
                    return Factory::$db;
                }
            };
        }
    }
}
namespace Joomla\Registry {
    final class Registry {
        private $data;
        public function __construct($data = null) { $this->data = (array) $data; }
        public function get($key, $default = null) { return $this->data[$key] ?? $default; }
    }
}
namespace {
    use Joomla\CMS\Factory;
    use Joomla\Registry\Registry;

    define('_JEXEC', 1);
    require dirname(__DIR__) . '/admin/helpers/discussion/discussion.php';

    $checks = 0; $failures = array();
    function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }
    function same($got, $want, $label) { check($got === $want, $label . ' (got: ' . var_export($got, true) . ')'); }

    $B = 'FlexicontentDiscussionBBCode';
    $h = function ($text, $links = true) use ($B) { return $B::toHtml($text, $links, 'shop.test'); };
    $a = function ($url, $label = null) { return '<a href="' . $url . '" rel="nofollow ugc noopener" target="_blank">' . ($label ?? $url) . '</a>'; };


    /* *** 1. Tags *** */

    same($h('[b]a[/b] [i]b[/i] [u]c[/u] [s]d[/s]'), '<strong>a</strong> <em>b</em> <u>c</u> <s>d</s>', 'bold, italic, underline, strike');
    same($h('[B]a[/b]'), '<strong>a</strong>', 'the case of a tag does not matter');
    same($h('[b]a [i]b[/i][/b]'), '<strong>a <em>b</em></strong>', 'nested tags');
    same($h("[b]a\nb[/b]"), "<strong>a<br>\nb</strong>", 'line breaks inside a tag');
    same($h('a[i] = b[0]'), 'a[i] = b[0]', 'a tag that is not closed stays as text');
    same($h('[b]a [i]b[/b] c[/i]'), '<strong>a [i]b</strong> c[/i]', 'crossed tags stay balanced');
    same($h('x[/b]'), 'x[/b]', 'a closing tag alone stays as text');
    same($h('[img]x[/img] [size=5]y[/size]'), '[img]x[/img] [size=5]y[/size]', 'unknown tags stay as text');

    same($h('[quote]Hi[/quote]Answer'), '<blockquote class="fcdc-quote">Hi</blockquote>Answer', 'quote');
    same($h("[quote=Anna]\nHi\n[/quote]\n\nAnswer"), '<blockquote class="fcdc-quote"><cite class="fcdc-cite">Anna:</cite>Hi</blockquote>Answer', 'quote with a name, no empty lines around it');
    same($h('[quote name="Anna"]Hi[/quote]'), '<blockquote class="fcdc-quote"><cite class="fcdc-cite">Anna:</cite>Hi</blockquote>', 'quote with name="..."');
    same($h('[quote=<script>]x[/quote]'), '<blockquote class="fcdc-quote"><cite class="fcdc-cite">&lt;script&gt;:</cite>x</blockquote>', 'the name is escaped');
    same($h("> a\n> > b"), '<blockquote class="fcdc-quote">a<blockquote class="fcdc-quote">b</blockquote></blockquote>', 'a quote in quoted lines');
    same($h("> [b]a[/b]\n> b"), "<blockquote class=\"fcdc-quote\"><strong>a</strong><br>\nb</blockquote>", 'tags in quoted lines');
    same($h("[b]x\n> y[/b]"), "[b]x<blockquote class=\"fcdc-quote\">y[/b]</blockquote>", 'a tag cannot start outside of quoted lines and end inside');
    same($h("[quote]\n> a\n[/quote]"), '<blockquote class="fcdc-quote"><blockquote class="fcdc-quote">a</blockquote></blockquote>', 'quoted lines inside [quote]');
    check(substr_count($h(str_repeat('[quote]', 50) . 'x' . str_repeat('[/quote]', 50)), '<blockquote') === $B::MAX_NESTING, 'the nesting is limited');
    check(substr_count($h(str_repeat('>', 50) . ' x'), '<blockquote') === $B::MAX_NESTING, 'the nesting of quoted lines is limited');


    /* *** 2. Code *** */

    same($h('See [code]https://spam.test/x[/code].'), 'See <code class="fcdc-code">https://spam.test/x</code>.', 'an address in code is not a link');
    same($h('[code][b]a[/b] <i>[/code]'), '<code class="fcdc-code">[b]a[/b] &lt;i&gt;</code>', 'nothing is formatted in code, html is escaped');
    same($h("Run:\n[code]\na\n  b\n[/code]\nDone"), "Run:<pre class=\"fcdc-pre\"><code class=\"fcdc-code\">a\n  b</code></pre>Done", 'a block of code keeps its lines');
    same($h("[code]\n> a\n[/code]"), '<pre class="fcdc-pre"><code class="fcdc-code">&gt; a</code></pre>', 'a > line in code is not a quote');
    same($h("> [code]a\n> b[/code]"), "<blockquote class=\"fcdc-quote\"><pre class=\"fcdc-pre\"><code class=\"fcdc-code\">a\nb</code></pre></blockquote>", 'quoted code');
    same($h("[code]\n> a"), '[code]<blockquote class="fcdc-quote">a</blockquote>', 'code that is not closed does not stop the quotes');
    same($h("> [code]a\nb[/code]"), "<blockquote class=\"fcdc-quote\">[code]a</blockquote>b[/code]", 'code cannot start in quoted lines and end outside');


    /* *** 3. Links *** */

    same($h('[url=https://a.test/?x=1&y=2]the [b]site[/b][/url]'), $a('https://a.test/?x=1&amp;y=2', 'the <strong>site</strong>'), 'link with a text');
    same($h('[url]https://a.test/p[/url]'), $a('https://a.test/p'), 'link without a text');
    same($h('[url="https://a.test/"][/url]'), $a('https://a.test/'), 'address in quotes, empty text');
    same($h('[url=https://a.test]https://b.test[/url]'), $a('https://a.test', 'https://b.test'), 'no link inside a link');
    same($h('[url=javascript:alert(1)]x[/url]'), '[url=javascript:alert(1)]x[/url]', 'only http and https');
    check(strpos($h('[url=https://a.test" onclick="x]y[/url]'), '<a ') === false, 'no attribute through the address');
    same($h('[b]https://a.test/x[/b]'), '<strong>' . $a('https://a.test/x') . '</strong>', 'an address inside a tag');
    same($h('(https://a.test/x).'), '(' . $a('https://a.test/x') . ').', 'the punctuation is not part of the address');

    same($h('See https://a.test/x.', false), 'See https://a.test/x.', 'links not allowed: the address is text');
    same($h('[url=https://a.test]the site[/url]', false), 'the site (https://a.test)', 'links not allowed: the address follows the text');
    same($h('[url]https://a.test[/url]', false), 'https://a.test', 'links not allowed: [url]');
    same($h('https://shop.test/p', false), $a('https://shop.test/p'), 'the links of the site are always clickable');
    same($h('[url=http://www.shop.test:8080/p]p[/url]', false), $a('http://www.shop.test:8080/p', 'p'), 'with www and a port');

    foreach (array('https://shop.test.evil.test/', 'https://evil.test/?u=https://shop.test/', 'https://shop.test@evil.test/',
        'https://shop.test:80@evil.test/', 'https://shop.test\\@evil.test/', 'https://evil.test\\@shop.test/', 'https://notshop.test/') as $url)
    {
        check(!$B::isOwnLink($url, 'shop.test'), 'not a link of the site: ' . $url);
    }

    check(!$B::isOwnLink('https://shop.test/', ''), 'no host of the site: no own links');
    check($B::hasLinks('a https://a.test b', 'shop.test'), 'has a link');
    check($B::hasLinks('[url=https://a.test]x[/url]', 'shop.test'), 'has a link in a tag');
    check(!$B::hasLinks('[code]https://a.test[/code]', 'shop.test'), 'a link in code does not count');
    check(!$B::hasLinks('https://shop.test/p. [url]https://shop.test[/url]', 'shop.test'), 'the links of the site do not count');
    check(!$B::hasLinks('no link', 'shop.test'), 'no link');


    /* *** 4. Plain text (emails, lists of the manager) *** */

    same($B::plain('[b]Bold[/b] [url=https://a.test]site[/url] [url]https://b.test[/url] [code]c[/code]'), 'Bold site (https://a.test) https://b.test c', 'plain text');
    same($B::plain("[quote=Anna]Hi[/quote]\n> q\na[i] <b>"), "Anna: Hi\n> q\na[i] <b>", 'plain text: quoted lines, unknown text and html stay as written');


    /* *** 5. Whatever is written, only the tags of the parser are in the HTML, and they are balanced *** */

    $pieces = array('[b]', '[/b]', '[i]', '[/i]', '[s]', '[/s]', '[quote]', '[quote=a"b]', '[/quote]', '[code]', '[/code]', '[url]', '[/url]',
        '[url=https://a.test]', '[url=x]', 'https://a.test/', '<script>', '"', "'", '&', "\n", "\n> ", '> ', ' ', 'text', "\x01", "\x02", "\x03", "\x040\x04", '[', ']');
    mt_srand(7);
    $bad = '';

    for ($n = 0; $n < 4000 && $bad === ''; $n++)
    {
        $text = '';

        for ($k = mt_rand(1, 14); $k > 0; $k--)
        {
            $text .= $pieces[mt_rand(0, count($pieces) - 1)];
        }

        $html = $h($text, (bool) ($n % 2));
        $open = array();

        preg_match_all('~<(/?)([a-z]+)((?: (?:class|href|rel|target)="[^"<>]*")*)>~', $html, $tags, PREG_SET_ORDER);

        foreach ($tags as $tag)
        {
            if ($tag[2] === 'br')
            {
                continue;
            }

            if (!in_array($tag[2], array('strong', 'em', 'u', 's', 'a', 'blockquote', 'cite', 'code', 'pre'), true))
            {
                $bad = 'tag ' . $tag[2];
            }
            elseif ($tag[1] === '')
            {
                $open[] = $tag[2];
            }
            elseif (array_pop($open) !== $tag[2])
            {
                $bad = 'not balanced';
            }
        }

        $rest = preg_replace('~<(/?)([a-z]+)((?: (?:class|href|rel|target)="[^"<>]*")*)>~', '', $html);

        if ($open || strpbrk($rest, "<>\"\x01\x02\x03\x04") !== false)
        {
            $bad = $bad ?: 'raw characters or open tags';
        }

        if ($bad !== '')
        {
            $bad .= ': ' . json_encode($text) . ' => ' . json_encode($html);
        }
    }

    check($bad === '', 'random texts give safe HTML (' . $bad . ')');
    check(strlen($h(str_repeat('[code]', 10000))) > 0 && strlen($h(str_repeat('[b]', 20000) . '[/i]')) > 0, 'a long text of tags is handled');


    /* *** 6. Whose links are clickable *** */

    final class UserDouble {
        public $id, $moderator;
        public function __construct($id, $moderator = false) { $this->id = $id; $this->moderator = $moderator; }
        public function authorise($action, $asset) { return $this->moderator; }
    }
    Factory::$users = array(5 => new UserDouble(5), 6 => new UserDouble(6, true));

    $field = function ($mode = null) { return (object) array('parameters' => new Registry($mode === null ? array() : array('dc_links' => $mode))); };
    $by    = function ($user_id, array $more = array()) { return (object) ($more + array('user_id' => $user_id, 'content_id' => 42, 'is_official' => 0, 'attribs' => '')); };
    $D     = 'FlexicontentDiscussion';

    foreach (array(
        // mode => guest, logged user, official author, moderator
        'all'        => array(true, true, true, true),
        'registered' => array(false, true, true, true),
        'trusted'    => array(false, false, true, true),
        'none'       => array(false, false, false, false),
    ) as $mode => $want)
    {
        same(array(
            $D::linksAllowed($field($mode), $by(0)),
            $D::linksAllowed($field($mode), $by(5)),
            $D::linksAllowed($field($mode), $by(5, array('is_official' => 1))),
            $D::linksAllowed($field($mode), $by(6)),
        ), $want, 'links of: ' . $mode);
    }

    same($D::linksMode($field()), 'registered', 'by default the links of guests are not clickable');
    same($D::linksMode($field('bogus')), 'registered', 'unknown setting');
    check($D::linksAllowed($field('none'), $by(0, array('attribs' => '{"links":1}'))), 'a moderator allows the links of a comment');
    check(!$D::linksAllowed($field('all'), $by(6, array('attribs' => '{"links":0}'))), 'a moderator disables the links of a comment');


    /* *** 7. The decision of the moderator is stored with the other attributes *** */

    Factory::$db = $db = new class {
        public $attribs = '', $query = '';
        public function setQuery($q) { $this->query = $q; return $this; }
        public function loadResult() { return $this->attribs; }
        public function quote($v) { return "'" . $v . "'"; }
        public function execute() { if (preg_match("~SET attribs = '(.*)' WHERE id = 3$~", $this->query, $m)) $this->attribs = $m[1]; return true; }
    };

    $db->attribs = '{"reactions":{"love":2}}';
    $D::moderate($field(), (object) array('id' => 3), 'links_on');
    same(json_decode($db->attribs, true), array('reactions' => array('love' => 2), 'links' => 1), 'allow links');
    $D::moderate($field(), (object) array('id' => 3), 'links_off');
    same(json_decode($db->attribs, true), array('reactions' => array('love' => 2), 'links' => 0), 'disable links');
    $D::setLinks(3, null);
    same(json_decode($db->attribs, true), array('reactions' => array('love' => 2)), 'back to the setting of the field');
    $db->attribs = '{"links":1}';
    $D::setLinks(3, null);
    same($db->attribs, '', 'nothing left');


    /* *** The written text is stored as it was written *** */

    foreach (array('I <3 it', 'if a < b then c > d', '[code]<div class="x">hi</div>[/code]', 'x <script>alert(1)</script> y', '&lt;b&gt; & "q"', '> quoted', "tab\there") as $written) {
        same($B::clean($written), $written, 'stored unchanged');
    }
    same($h('I <3 it'), 'I &lt;3 it', "a '<' is displayed as text");
    same($h($B::clean('[code]<div class="x">hi</div>[/code]')), '<code class="fcdc-code">&lt;div class=&quot;x&quot;&gt;hi&lt;/div&gt;</code>', 'HTML inside [code] is displayed as text');
    check(!preg_match('~<(?!/?(?:p|br|strong)\b)~', $h($B::clean('<img src=x onerror=alert(1)><b>x</b><script>y</script>'))), 'no tag of the text reaches the page');
    same($B::clean("a\r\nb\rc"), "a\nb\nc", 'line breaks');
    same($B::clean("a\x00\x01\x1B\x7Fb"), 'ab', 'control characters are removed');
    same($B::clean("a\xC3(b"), 'a?(b', 'invalid UTF-8 is replaced');
    same($B::clean(array('x')), '', 'not a text');
    same($B::clean('ééé', 5), 'éé', 'cut at a whole character');
    same(FlexicontentCommentTranslations::filter('je <3 ça', 30000), 'je <3 ça', 'the same for a translation');

    // The edit form of the manager cleans the text with the same function
    $xml = simplexml_load_file(dirname(__DIR__) . '/admin/models/forms/discussion.xml');
    same((string) $xml->xpath('//field[@name="text"]')[0]['filter'], 'FlexicontentDiscussionBBCode::clean', 'the filter of the edit form');
    check(is_callable(explode('::', 'FlexicontentDiscussionBBCode::clean')), 'the filter of the edit form can be called');


    if ($failures)
    {
        fwrite(STDERR, count($failures) . ' of ' . $checks . " checks failed:\n - " . implode("\n - ", $failures) . "\n");
        exit(1);
    }

    echo $checks . " checks passed\n";
}
