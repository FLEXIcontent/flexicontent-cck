<?php
/**
 * Reviews: the page of a guest can come from the page cache with the token of another visitor. The server answers
 * a refused token with a JSON having the current token, and the script repeats the request once with it.
 *
 *   php tests/review-token-retry.php
 */

$root     = dirname(__DIR__);
$checks   = 0;
$failures = array();

function check($ok, $label) { global $checks, $failures; $checks++; if (!$ok) $failures[] = $label; }

$controller = file_get_contents($root . '/site/controller.php');
$js         = file_get_contents($root . '/site/assets/js/fcvote.js');

// Server: the review handlers do not die with a text, they answer with the token
foreach (array('storereviewform', 'deletereviewform', 'votereviewuseful', 'savereviewedit', 'moderateReview') as $method)
{
	preg_match('~function ' . $method . '\([^)]*\)\s*\{(.*?)\n\t\}~s', $controller, $m);
	$body = $m[1] ?? '';
	check($body !== '' && strpos($body, '$this->checkReviewToken();') !== false, $method . ': checks the token with the answer that has a token');
	check(strpos(substr($body, 0, 300), "die(") === false, $method . ': does not die with a text');
}

preg_match('~private function checkReviewToken\(\)(.*?)\n\t\}~s', $controller, $m);
check(strpos($m[1] ?? '', "'token' => \\Joomla\\CMS\\Session\\Session::getFormToken()") !== false, 'the refused token is answered with the current token');
check(strpos($m[1] ?? '', "'error' => 1") !== false && strpos($m[1] ?? '', "'html'") !== false, 'the answer has error and html (the forms show html)');

// Client: every POST that carries a token goes through fcvote_fetch
check(substr_count($js, "fcvote_fetch(url, {\n\t\t\tmethod: 'POST'") + substr_count($js, "fcvote_fetch(url, {\n\t\t\t\tmethod: 'POST'") === 6, 'the 6 POST requests with a token use fcvote_fetch');

// Client behaviour, run with node when it is available
$node = trim((string) shell_exec('command -v node 2>/dev/null'));

if ($node !== '')
{
	$start = strpos($js, 'function fcvote_fetch(');
	$end   = strpos($js, "\n\t\treturn old;\n\t}\n", $start);
	$code  = substr($js, $start, $end - $start) . "\n\t\treturn old;\n\t}\n";

	$t1 = str_repeat('a', 32);
	$t2 = str_repeat('b', 32);

	$script = <<<JS
const assert = require('assert');
const log = [];
global.window = {}; global.Joomla = {optionsStorage: {'csrf.token': '$t1'}};
const btn = {attrs: {'data-token': '$t1'}, hasAttribute: n => n in btn.attrs, setAttribute: (n, v) => { btn.attrs[n] = v; }};
const inp = {name: '$t1', hasAttribute: () => false};
global.document = {querySelectorAll: sel => sel.indexOf('$t1') > -1 ? [btn, inp] : []};
function reply(data) { return {clone: () => ({json: () => data === null ? Promise.reject(new Error('text')) : Promise.resolve(data)}), json: () => Promise.resolve(data)}; }
let answers;
global.fetch = (url, o) => { log.push(Array.from(o.body.keys())); return Promise.resolve(answers.shift()); };
$code
(async () => {
	// refused with a token: the request is repeated once with the new token, the page uses the new token
	answers = [reply({error: 1, msg: 'x', token: '$t2'}), reply({error: 0, ok: 1})];
	let body = new URLSearchParams(); body.set('review_id', '3'); body.set('$t1', '1');
	let r = await fcvote_fetch('u', {method: 'POST', body});
	assert.deepStrictEqual((await r.json()), {error: 0, ok: 1});
	assert.deepStrictEqual(log, [['review_id', '$t1'], ['review_id', '$t2']]);
	assert.strictEqual(btn.attrs['data-token'], '$t2'); assert.strictEqual(inp.name, '$t2'); assert.strictEqual(Joomla.optionsStorage['csrf.token'], '$t2');

	// refused again: only one retry
	log.length = 0;
	answers = [reply({error: 1, token: '$t2'}), reply({error: 1, token: '$t1'}), reply({error: 0})];
	body = new FormData(); body.set('$t1', '1');
	r = await fcvote_fetch('u', {method: 'POST', body});
	assert.strictEqual(log.length, 2);
	assert.strictEqual((await r.json()).error, 1);

	// an error without a token, and a text answer: the response is returned as it is
	log.length = 0;
	answers = [reply({error: 1, msg: 'The review was not found'})];
	await fcvote_fetch('u', {method: 'POST', body: new URLSearchParams({a: '1'})});
	answers = [reply(null)];
	await fcvote_fetch('u', {method: 'POST', body: new URLSearchParams({a: '1'})});
	assert.strictEqual(log.length, 2);
	console.log('ok');
})().catch(e => { console.log('FAIL ' + e.message); process.exit(1); });
JS;

	$file = tempnam(sys_get_temp_dir(), 'fcvote') . '.js';
	file_put_contents($file, $script);
	$out = trim((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' 2>&1'));
	unlink($file);
	check($out === 'ok', 'client: retries once with the new token and updates the page (' . $out . ')');
}

echo $failures ? "FAILED:\n - " . implode("\n - ", $failures) . "\n" : '';
echo "$checks checks " . ($failures ? count($failures) . ' failed' : 'passed') . "\n";
exit($failures ? 1 : 0);
