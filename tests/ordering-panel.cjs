'use strict';
// Ordering selector as a button with a side panel, in a browser: the real orderby_box_attribs() and
// listings_filter_form_body.php, ordering-panel.js / .css, ajax-ordering.js, tmpl-common.js and Choices.js.
// Run: node tests/ordering-panel.cjs [folder for screenshots]  (needs playwright and php)
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const file = name => path.resolve(__dirname, '..', name);
const read = name => fs.readFileSync(file(name), 'utf8');
const shots = process.argv[2];

const php = `namespace Joomla\\CMS\\Uri { class Uri { static function root($p) { return ''; } } }
namespace Joomla\\CMS\\Language { class Text { static function _($s) { static $l; $l = $l ?? parse_ini_file($GLOBALS['argv'][2]); return $l[$s] ?? $s; } } }
namespace Joomla\\CMS { class Factory { static $app; static function getApplication() { return self::$app; } } }
namespace {
use Joomla\\CMS\\Factory;
define('_JEXEC', 1); define('DS', '/'); define('JPATH_SITE', ''); define('FLEXI_VHASH', '1');
class P { public $v; function __construct($v) { $this->v = $v; } function get($n, $d = null) { return $this->v[$n] ?? $d; } }
class App { public $input, $head = []; function getDocument() { return $this; } function addStyleSheet($u) { $this->head[] = $u; } function addScript($u) { $this->head[] = $u; } }
class In { function getInt() { return 0; } function getCmd() { return ''; } function get($n, $d = '') { return $GLOBALS['vars'][$n] ?? $d; } }
$source = file_get_contents($argv[1] . '/site/classes/helpers/html.php');
$method = function ($name) use ($source) { preg_match('/^\\tstatic function ' . $name . '\\(.*?^\\t\\}/ms', $source, $m); return $m[0]; };
eval('use Joomla\\CMS\\Factory; class flexicontent_html { static function getToolTip($t, $c) { return htmlspecialchars("<strong>$t</strong>$c"); }
  static function limit_selector() { return ""; } static function layout_selector() { return ""; }
  static function getOrderbyOptions() { return ["" => "Use Default Order", "rdate" => "Added -- Most Recent first", "hits" => "Popularity -- Most views first", "ralpha" => "Title <b> & \\"Reverse\\""]; }
  static function orderby_selector($p, $f, $a, $e, $sfx) { if (!$p->get("orderby_override$sfx")) return "";
    $v = Joomla\\CMS\\Factory::getApplication()->input->get("orderby$sfx") ?: $p->get("orderby$sfx"); $h = "";
    foreach (self::getOrderbyOptions() as $k => $t) $h .= "<option value=\\"$k\\"" . ($k === $v ? " selected" : "") . ($k === $p->get("orderby$sfx") ? " data-is-default-value=\\"1\\"" : "") . ">" . htmlspecialchars($t) . "</option>";
    return "<select id=\\"orderby$sfx\\" name=\\"orderby$sfx\\" class=\\"use_select2_lib\\" form=\\"adminForm\\" onchange=\\"adminFormPrepare(this.form, 2);\\">$h</select>"; }'
  . $method('orderby_box_attribs') . '}');
class V { public $params, $filters = [], $lists = ['filter' => ''], $items = [1], $pageNav, $resultsCounter = 'Results'; function run($f) { include $f; } }
$vars = json_decode($argv[4], true); Factory::$app = new App; Factory::$app->input = new In;
$v = new V; $v->params = new P(json_decode($argv[3], true) + ['show_alpha' => 0, 'orderby' => 'rdate', 'orderby_2nd' => 'rdate', 'orderby_override' => 1]);
$v->pageNav = new class { function getPagesCounter() { return ''; } };
// filters.php is not what is tested
$copy = tempnam(sys_get_temp_dir(), 'fc'); file_put_contents($copy, preg_replace('/^file_exists.*?;/ms', '', file_get_contents($argv[1] . '/site/tmpl_common/listings_filter_form_body.php'), 1));
ob_start(); $v->run($copy); unlink($copy); echo json_encode([ob_get_clean(), Factory::$app->head]); }`;
const body = (params, vars) => JSON.parse(execFileSync('php', ['-d', 'display_errors=stderr', '-r', php, file('.'),
  file('site/language/en-GB/en-GB.com_flexicontent.ini'), JSON.stringify(params), JSON.stringify(vars)], {encoding: 'utf8'}));

const items = {rdate: 'ab', '': 'ab', hits: 'fe', ralpha: 'ca'};
function render(url, opts) {
  const vars = Object.fromEntries(url.searchParams), [html, head] = body(opts.params, vars);
  const src = f => f.endsWith('.css') ? `<link rel="stylesheet" href="${f}">` : `<script src="${f}"></script>`;
  const js = n => `<script src="/components/com_flexicontent/assets/js/${n}.js"></script>`;
  return `<!DOCTYPE html><html dir="${opts.dir || 'ltr'}"><head><meta name="viewport" content="width=device-width,initial-scale=1">
    <script>window.Joomla={JText:{_:k=>k},getOptions:()=>null}; window.jbase_url_fc='/';</script>
    <link rel="stylesheet" href="/components/com_flexicontent/assets/css/flexicontent.css"><link rel="stylesheet" href="/components/com_flexicontent/assets/css/j4x.css">
    <style>${read('site/librairies/choicesjs/choices.min.css')} body{font:16px/1.5 sans-serif;margin:16px} .item{display:block;height:300px;clear:both}</style>
    ${js('form-utils')}<script src="/choices.js"></script>${js('flexi-lib')}${js('tmpl-common')}${opts.ajax ? js('ajax-ordering') : ''}${head.map(src).join('')}
    <script>window.fc_Choices=window.Choices;window.fc_use_choicesjs=true;window.skip_select2_js=0;FlexiForm.ready(()=>fc_attachSelect2(document.body));</script>
  </head><body><div id="flexicontent"><div class="fcfilter_form_component"><form action="/cat" method="post" id="adminForm">${html}</form></div>
  <div class="list">${[...items[vars.orderby || '']].map(i => `<a class="item" href="/item">${i}</a>`).join('')}</div></div>${opts.slow ? `<script>(function () { const shown = s => !!document.querySelector(s).offsetParent;
    seen.early = {button: shown('.fc_ordering_btn'), select: shown('.fc_orderby_selector')}; })();</script><script src="/slow.js"></script>` : ''}</body></html>`;
}

(async () => {
  const browser = await chromium.launch();
  async function scenario(name, opts, run) {
    const context = await browser.newContext({viewport: {width: opts.width || 390, height: 700}, reducedMotion: 'reduce'});
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    const errors = [], lists = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.route('**/*', async route => {
      const req = route.request(), url = new URL(req.url()), asset = url.pathname.match(/^\/components\/com_flexicontent\/(assets\/.+\.(js|css))$/);
      if (asset) return route.fulfill({contentType: asset[2] === 'js' ? 'text/javascript' : 'text/css', body: read('site/' + asset[1])});
      if (url.pathname === '/choices.js') return route.fulfill({contentType: 'text/javascript', body: read('site/librairies/choicesjs/choices.min.js')});
      if (url.pathname === '/slow.js') { await new Promise(r => setTimeout(r, 400)); return route.fulfill({contentType: 'text/javascript', body: ''}); }
      if (url.pathname === '/item') return route.fulfill({contentType: 'text/html', body: '<h1>Item</h1>'});
      if (url.pathname !== '/cat') return route.fulfill({status: 404, body: ''});
      if (!req.isNavigationRequest()) lists.push(url.search);
      await route.fulfill({contentType: 'text/html', body: render(url, opts)});
    });
    const t = {page, lists,
      label: () => page.textContent('.fc_ordering_btn_text'),
      search: () => page.evaluate(() => location.pathname + location.search),
      list: want => page.waitForFunction(w => [...document.querySelectorAll('.item')].map(e => e.textContent).join('') === w && !document.querySelector('[aria-busy]'), want),
      current: () => page.locator('dialog [aria-current]').allTextContents(),
      closed: () => page.waitForSelector('dialog', {state: 'detached'}),
      shot: n => shots && page.screenshot({path: path.join(shots, n + '.png')}),
      pick: async text => { await page.click('.fc_ordering_btn'); await page.click(`dialog button >> text="${text}"`); await t.closed(); }};
    try {
      if (opts.noDialog) await page.addInitScript(() => { delete window.HTMLDialogElement; });
      if (opts.slow) await page.addInitScript(() => {
        window.seen = {shift: 0};
        new PerformanceObserver(l => l.getEntries().forEach(e => { seen.shift += e.value; })).observe({type: 'layout-shift', buffered: true});
      });
      await page.goto('https://fixture.invalid/cat' + (opts.query || '')); await t.list(opts.want || 'ab');
      if (opts.slow) await page.waitForTimeout(300);
      await run(t);
      assert.deepEqual(errors, []);
      console.log('ok   ' + name);
    } catch (e) { console.error('FAIL ' + name + '\n', e); process.exitCode = 1; }
    await context.close();
  }
  const HITS = 'Popularity -- Most views first', TITLE = 'Title <b> & "Reverse"', RECENT = 'Added -- Most Recent first';

  await Promise.all([
    scenario('panel: open, close, pick (AJAX)', {ajax: 1, params: {orderby_display: 1}}, async t => {
      const {page} = t;
      assert.equal(await t.label(), 'Sort');
      assert.equal(await page.locator('.fc_orderby_selector').isVisible(), false);
      assert.equal(await page.locator('.hasTooltip').count(), 0);
      await t.shot('button');
      await page.click('.fc_ordering_btn');
      assert.deepEqual(await t.current(), [RECENT]);
      assert.deepEqual(await page.locator('dialog li').allTextContents(), ['Use Default Order', RECENT, HITS, TITLE]);
      const box = await page.locator('dialog').boundingBox();
      assert.equal(Math.round(box.x + box.width), 390); assert.equal(Math.round(box.height), 700); assert.equal(box.width, 256);
      const [text, icon, form] = await page.evaluate(() => ['.fc_ordering_btn_text', '.fc_ordering_icon', '#adminForm'].map(s => document.querySelector(s).getBoundingClientRect().right));
      assert.ok(text < icon); assert.equal(icon, form, 'at the end of the row');
      await t.shot('panel');
      await page.keyboard.press('Escape'); await t.closed();
      assert.equal(await page.evaluate(() => document.activeElement.className), 'fc_ordering_btn');
      await page.click('.fc_ordering_btn'); await page.click('.fc_ordering_close'); await t.closed();
      await page.click('.fc_ordering_btn'); await page.mouse.click(10, 400); await t.closed();
      await t.pick(RECENT);
      assert.deepEqual(t.lists, [], 'nothing to sort yet');
      await t.pick(HITS); await t.list('fe');
      assert.equal(await t.search(), '/cat'); assert.equal(await t.label(), HITS); assert.equal(t.lists.length, 1);
      await t.shot('chosen');
      await page.click('.fc_ordering_btn'); assert.deepEqual(await t.current(), [HITS]);
      await page.keyboard.press('ArrowDown'); await page.keyboard.press('Enter'); await t.closed(); await t.list('ca');
      assert.equal(await t.label(), TITLE);
      await page.reload(); await t.list('ca');
      await page.waitForFunction(l => document.querySelector('.fc_ordering_btn_text').textContent === l, TITLE);
      await page.click('.item >> nth=0'); await page.waitForSelector('h1'); await page.goBack(); await t.list('ca');
      await page.waitForFunction(l => document.querySelector('.fc_ordering_btn_text').textContent === l, TITLE);
      await t.pick('Use Default Order'); await t.list('ab'); assert.equal(await t.label(), 'Sort');
    }),
    scenario('panel with page reload, Back shows the older ordering', {params: {orderby_display: 1}}, async t => {
      await t.pick(HITS); await t.page.waitForURL('**/cat?orderby=hits&cc=p'); await t.list('fe');
      assert.equal(await t.label(), HITS);
      await t.page.goBack(); await t.list('ab');
      await t.page.waitForFunction(() => document.querySelector('.fc_ordering_btn_text').textContent === 'Sort');
      await t.pick(HITS); await t.page.waitForURL('**/cat?orderby=hits&cc=p');
    }),
    scenario('button on mobile, dropdown on desktop', {ajax: 1, width: 1000, params: {orderby_display: 2}}, async t => {
      const {page} = t;
      assert.equal(await page.locator('.fc_ordering_btn').isVisible(), false);
      assert.equal(await page.locator('.fc_orderby_selector.hasTooltip[title]').isVisible(), true);
      await page.click('.choices'); await page.click(`.choices__list--dropdown .choices__item >> text="${HITS}"`); await t.list('fe');
      await page.setViewportSize({width: 390, height: 700});
      assert.equal(await page.locator('.fc_orderby_selector').isVisible(), false);
      assert.equal(await t.label(), HITS);
      await t.pick(TITLE); await t.list('ca');
      await page.setViewportSize({width: 1000, height: 700});
      assert.equal((await page.textContent('.choices__list--single')).trim(), TITLE);
    }),
    scenario('two levels, form replaced by AJAX filtering', {ajax: 1, width: 1000, params: {orderby_display: 1, orderby_override_2nd: 1, show_item_total: 1}}, async t => {
      const {page} = t;
      await t.shot('two');
      const [total, first, second] = await page.evaluate(() => ['.fc_item_total_data', '.fc_ordering_panel', '.fc_2nd_level'].map(s => { const r = document.querySelector(s).getBoundingClientRect(); return [r.left, r.right, r.top + r.height / 2]; }));
      assert.ok(total[1] < 200 && first[0] > 600 && first[1] < second[0]); assert.ok(Math.abs(first[2] - second[2]) < 2);
      await page.click('.fc_2nd_level .fc_ordering_btn');
      assert.equal(await page.textContent('dialog .fc_ordering_title'), 'Sort by (2 level)');
      await t.shot('desktop');
      await page.click(`dialog button >> text="${HITS}"`); await t.closed(); await t.list('ab');
      assert.match(t.lists[0], /orderby_2nd=hits/);
      await page.evaluate(() => { const f = document.getElementById('adminForm'); f.outerHTML = f.outerHTML;
        document.dispatchEvent(new CustomEvent('fc:filterComplete')); });
      await page.click('.fc_2nd_level .fc_ordering_btn'); assert.equal(await page.locator('dialog').count(), 1);
    }),
    ...[1, 2].flatMap(display => [390, 1000].map(width => scenario(`nothing moves while the page loads (display ${display}, ${width}px)`, {ajax: 1, width, slow: 1, params: {orderby_display: display}}, async t => {
      const seen = await t.page.evaluate(() => window.seen);
      const button = display === 1 || width === 390;
      assert.deepEqual(seen.early, {button, select: !button}, 'before the scripts ran');
      if (button) assert.equal(seen.shift, 0);
    }))),
    scenario('chosen ordering is in the HTML', {query: '?orderby=ralpha', want: 'ca', params: {orderby_display: 1}}, async t => {
      const html = body({orderby_display: 1}, {orderby: 'ralpha'})[0];
      assert.match(html, /fc_ordering_chosen" aria-haspopup="dialog" aria-label="Sort by: Title &lt;b&gt; &amp; &quot;Reverse&quot;"/);
      assert.equal(await t.label(), TITLE);
    }),
    scenario('browser without <dialog>: dropdown', {noDialog: 1, params: {orderby_display: 1}}, async t => {
      assert.equal(await t.page.locator('.fc_ordering_btn').isVisible(), false);
      assert.equal(await t.page.locator('.fc_orderby_selector').isVisible(), true);
    }),
    scenario('right-to-left', {dir: 'rtl', params: {orderby_display: 1}}, async t => {
      await t.page.click('.fc_ordering_btn');
      assert.equal(Math.round((await t.page.locator('dialog').boundingBox()).x), 0);
      await t.shot('rtl');
    }),
    scenario('dropdown is unchanged', {params: {}}, async t => {
      assert.equal(await t.page.locator('.fc_ordering_btn').count(), 0);
      assert.equal(await t.page.locator('.fc_orderby_box.hasTooltip[title] > .fc_orderby_selector').isVisible(), true);
      assert.equal(await t.page.locator('script[src*=ordering-panel], link[href*=ordering-panel]').count(), 0);
    }),
  ]);
  await browser.close();
})().catch(e => { console.error(e); process.exitCode = 1; });
