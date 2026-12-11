<?php
/**
 * Checks of the import of JComment comments into a 'discussion' field: text conversion, reactions, linking of the replies
 * (the parts that need no database)
 *
 * Run: php tests/discussion-import-jcomment.php
 */

define('_JEXEC', 1);

require __DIR__ . '/../admin/helpers/discussion/importjcomment.php';

$failed = array();
$count  = 0;

function check($ok, $label)
{
	global $failed, $count;
	$count++;
	$ok || $failed[] = $label;
}

$I = 'FlexicontentDiscussionImportJcomment';


/* *** Text *** */

check($I::convertText('Line 1<br />Line 2<br>Line 3') === "Line 1\nLine 2\nLine 3", 'line breaks');
check($I::convertText('комп&quot;ютер &amp; &lt;b&gt;') === 'комп"ютер & <b>', 'entities decoded once');
check($I::convertText('<script>x</script>Hi <b>there</b>') === 'xHi there', 'HTML tags removed');
check($I::convertText('[quote name="Oxana"]Quoted text[/quote]<br /><br />Answer') === "Oxana:\n> Quoted text\n\nAnswer", 'quote with a name');
check($I::convertText('[quote]Line A<br />Line B[/quote]Answer') === "> Line A\n> Line B\nAnswer", 'quote without a name, many lines');
check($I::convertText('[b]Bold[/b] [i]it[/i] [url=https://a.example]site[/url] [url]https://b.example[/url]') === '[b]Bold[/b] [i]it[/i] [url=https://a.example]site[/url] [url]https://b.example[/url]', 'the BBCode of the field is kept');
check($I::convertText('[url=www.a.example]site[/url] [url=/page]local[/url] [url]b.example[/url]') === '[url=http://www.a.example]site[/url] local (/page) b.example', 'addresses without http');
check($I::convertText('[size=3][color=red]Big[/color][/size] [img]https://a.example/i.png[/img] [email]a@b.example[/email]') === 'Big https://a.example/i.png a@b.example', 'other tags are removed, the addresses stay');
check($I::convertText('[code=php]https://a.example[/code]') === '[code]https://a.example[/code]', 'code stays code');
check($I::convertText("  \n<br />  ") === '', 'empty text');
check($I::convertText("a<br /><br /><br /><br />b") === "a\n\nb", 'many empty lines reduced');
check($I::convertText('Smile :) ;)') === 'Smile :) ;)', 'smileys stay');


/* *** Reactions *** */

check($I::reactions('', '{"like":1}') === array('like' => 1), 'reactions of guests');
check($I::reactions('{"like":2,"sad":1}', '{"sad":1,"like":0}') === array('like' => 2, 'sad' => 2), 'reactions added together');
check($I::reactions('not json', '{"bad key!":3,"ok":-1}') === array(), 'invalid reactions ignored');


/* *** Replies ***
 * JComment ids (import_id) -> new ids (id). Item 10: comment 27, reply 335 (parent 27), reply 445 to 335.
 * Reply 441 on item 10 has a parent of another item (an old JComments id) and the right comment in thread_id (437).
 * Reply 457 answers a comment that does not exist. Replies 600 / 601 answer each other (a loop).
 * Reply 700 is older than its comment 701 (linked anyway).
 */
$row = function ($id, $import, $content, $parent = 0, $thread = 0) {
	return array('id' => $id, 'import_id' => $import, 'content_id' => $content, 'jc_parent' => $parent, 'jc_thread' => $thread);
};
$rows = array(
	$row(1, 27, 10),
	$row(2, 335, 10, 27, 27),
	$row(3, 445, 10, 335, 335),
	$row(4, 43, 20),
	$row(5, 437, 10),
	$row(6, 441, 10, 43, 437),
	$row(7, 457, 10, 1072, 0),
	$row(8, 600, 10, 601, 601),
	$row(9, 601, 10, 600, 600),
	$row(10, 700, 30, 701, 701),
	$row(11, 701, 30),
);
$tree = $I::resolveTree($rows);

check($tree[1] === array('parent_id' => 0, 'thread_id' => 1, 'depth' => 0), 'comment is its own thread');
check($tree[2] === array('parent_id' => 1, 'thread_id' => 1, 'depth' => 1), 'reply');
check($tree[3] === array('parent_id' => 2, 'thread_id' => 1, 'depth' => 2), 'reply to a reply: root thread, level 2');
check($tree[6] === array('parent_id' => 5, 'thread_id' => 5, 'depth' => 1), 'parent of another item: linked by thread_id');
check($tree[7] === array('parent_id' => 0, 'thread_id' => 7, 'depth' => 0), 'missing parent: becomes a comment');
check(($tree[8]['parent_id'] === 0) !== ($tree[9]['parent_id'] === 0), 'a loop of replies is cut once');
check($tree[8]['thread_id'] === $tree[9]['thread_id'], 'the cut loop is one thread');
check($tree[10] === array('parent_id' => 11, 'thread_id' => 11, 'depth' => 1), 'reply older than its comment');


if ($failed)
{
	echo count($failed) . ' of ' . $count . " checks failed:\n - " . implode("\n - ", $failed) . "\n";
	exit(1);
}

echo $count . " checks passed\n";
