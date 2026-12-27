'use strict';
// AJAX Ordering of the category view, in a browser: the real ajax-ordering.js, tmpl-common.js, Choices.js, AJAX filtering
// script and pagination.php ("Load more" button) are run on a small category page.
// Run: node tests/ajax-ordering.cjs  (needs playwright and php)
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const file = name => path.resolve(__dirname, '..', name);
const read = name => fs.readFileSync(file(name), 'utf8');

const filterAjax = read('site/tmpl_common/listings_filter_form.php').split("<<<'JS'\n")[1].split('\nJS\n')[0];
const css = read('site/librairies/choicesjs/choices.min.css');
const loadMore = next => execFileSync('php', ['-r', `namespace Joomla\\CMS\\Uri { class Uri { static function getInstance() { return new self; } function toString($p) { return '/cat?orderby=hits'; } } }
namespace Joomla\\CMS\\Language { class Text { static function _($s) { return 'More %s'; } static function sprintf($s, $n) { return "More $n"; } } }
namespace { define('_JEXEC', 1); class V { public $params, $pageNav; function run($f) { include $f; } }
$v = new V; $v->params = new class { function get($n, $d = null) { return ['infinite_scroll' => 1, 'show_pagination_results' => 0][$n] ?? $d; } };
$v->pageNav = (object) ['limit' => 2, 'total' => 6, 'limitstart' => 0]; $v->run($argv[1]); }`, file('site/tmpl_common/pagination.php')], {encoding: 'utf8'});

const items = {'': ['a', 'b', 'c', 'd', 'e', 'f'], hits: ['f', 'e', 'd', 'c', 'b', 'a'], ralpha: ['c', 'a', 'f', 'b', 'e', 'd']};

function render(url, opts) {
  const vars = url.searchParams, order = vars.get('orderby') || '', start = +vars.get('start') || +vars.get('limitstart') || 0;
  const href = n => { const q = new URLSearchParams(vars); q.delete('start'); if (n) q.set('start', n); return '/cat' + (q.size ? '?' + q : ''); };
  const option = (v, t) => `<option value="${v}"${v === order ? ' selected' : ''}${v === 'rdate' ? ' data-is-default-value="1"' : ''}>${t}</option>`;
  const list = items[order].slice(start, start + 2);
  return `<!DOCTYPE html><html><head><title>${order}</title>
    <script>window.Joomla={JText:{_:k=>k},getOptions:()=>null}; window.jbase_url_fc='/';</script>
    <style>${css}</style>
    <script src="/js/form-utils.js"></script><script src="/js/choices.js"></script><script src="/js/flexi-lib.js"></script>
    <script src="/js/tmpl-common.js"></script>
    ${opts.mode === 0 ? '' : '<script src="/js/ajax-ordering.js"></script>'}
    ${opts.filterAjax ? `<script>${filterAjax}</script>` : ''}
    <script>window.fc_Choices=window.Choices;window.fc_use_choicesjs=true;window.skip_select2_js=0;FlexiForm.ready(()=>fc_attachSelect2(document.body));</script>
    <script>FlexiForm.ready(function(){ window.masonry=(window.masonry||0)+1; /* fcCreateMasonry */ });</script>
    <script>window.otherScript=(window.otherScript||0)+1;</script>
    ${order === 'hits' ? '<script src="/js/gallery.js"></script>' : ''}
  </head><body><a id="menu" href="/cat">Menu</a><div id="flexicontent"><section id="description">Text</section>
    ${opts.broken && order ? '' : '<aside>'}<div class="fcfilter_form_outer fcfilter_form_component"><form action="/cat" method="post" id="adminForm">
      <input type="text" name="filter" value="${vars.get('filter') || ''}">
      <div id="item_total"><span class="fc_item_total_data">Results ${start + 1}</span>
      <select id="orderby" name="orderby" class="use_select2_lib" form="adminForm" onchange="adminFormPrepare(this.form, 2);">
        ${option('', 'Default')}${option('hits', 'Hits')}${option('ralpha', 'Title')}</select></div>
      <input type="hidden" name="cid" value="2"></form></div>${opts.broken && order ? '' : '</aside>'}
    <div class="content"><div class="standard-block">${list.map(i => `<a class="item" href="/item">${i}</a>`).join('')}</div>
      <script>window.inList=(window.inList||0)+1;</script></div>
    ${opts.loadMore ? loadMore() : `<div class="pagination">${[0, 2, 4].map(n => `<a href="${href(n).replace(/&/g, '&amp;')}">${n / 2 + 1}</a>`).join('')}</div>`}
  </div></body></html>`;
}

(async () => {
  const browser = await chromium.launch();
  const js = {'form-utils': 'site/assets/js/form-utils.js', 'flexi-lib': 'site/assets/js/flexi-lib.js', 'tmpl-common': 'site/assets/js/tmpl-common.js',
    'ajax-ordering': 'site/assets/js/ajax-ordering.js', choices: 'site/librairies/choicesjs/choices.min.js'};

  async function scenario(name, opts, run) {
    const context = await browser.newContext({viewport: {width: 1000, height: 600}});
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    const errors = [], lists = [];
    let loads = 0;
    page.on('pageerror', e => errors.push(e.message));
    await page.route('**/*', async route => {
      const req = route.request(), url = new URL(req.url()), m = url.pathname.match(/^\/js\/(.+)\.js$/);
      if (m) return route.fulfill({contentType: 'text/javascript', body: m[1] === 'gallery' ? 'window.gallery=1;' : read(js[m[1]])});
      if (url.pathname === '/item') return route.fulfill({contentType: 'text/html', body: '<h1>Item</h1>'});
      if (url.pathname !== '/cat') return route.fulfill({status: 404, body: ''});
      if (req.isNavigationRequest()) loads++; else lists.push(url.search);
      if (opts.fail && !req.isNavigationRequest()) return route.fulfill({status: 500, body: ''});
      if (opts.slow && url.searchParams.get('orderby') === 'hits') await new Promise(r => setTimeout(r, 400));
      try { await route.fulfill({contentType: 'text/html', body: render(url, opts)}); } catch (e) { /* aborted */ }
    });
    const t = {page, lists, loads: () => loads,
      search: () => page.evaluate(() => location.pathname + location.search),
      list: want => page.waitForFunction(want => [...document.querySelectorAll('.item')].map(e => e.textContent).join('') === want
        && !document.getElementById('flexicontent').hasAttribute('aria-busy'), want),
      // As a visitor: open the Choices.js dropdown and pick
      sort: async text => { await page.click('.choices'); await page.click(`.choices__list--dropdown .choices__item >> text="${text}"`); },
      open: (q = '') => page.goto('https://fixture.invalid/cat' + q)};
    try {
      await run(t);
      assert.deepEqual(errors, []);
      console.log('ok   ' + name);
    } catch (e) { console.error('FAIL ' + name + '\n', e); process.exitCode = 1; }
    await context.close();
  }

  const selected = page => page.evaluate(() => [document.getElementById('orderby').value, document.querySelector('.choices__list--single').textContent.trim()]);

  await Promise.all([
    scenario('sort, paginate, reload, back', {}, async t => {
      await t.open(); await t.list('ab');
      await t.page.evaluate(() => { window.mark = 1; document.getElementById('description').mark = 1; });
      await t.sort('Hits'); await t.list('fe');
      assert.equal(await t.search(), '/cat');
      assert.deepEqual(await t.page.evaluate(() => [window.mark, document.getElementById('description').mark, window.masonry, window.otherScript, window.inList, window.gallery, document.querySelectorAll('.choices').length]),
        [1, 1, 2, 1, 2, 1, 1], 'no reload, form and description kept, only the scripts of the items run again');
      await t.page.click('.pagination a >> text="2"'); await t.list('dc');
      assert.equal(await t.search(), '/cat');
      assert.equal(await t.page.textContent('.fc_item_total_data'), 'Results 3');
      assert.equal(t.loads(), 1);
      await t.page.reload(); await t.list('dc');
      assert.deepEqual(await selected(t.page), ['hits', 'Hits']);
      await t.page.click('.item'); await t.page.waitForSelector('h1');
      await t.page.goBack(); await t.list('dc');
      assert.equal(await t.search(), '/cat');
      // The menu link of the same page is a fresh visit
      await t.page.click('#menu'); await t.list('ab');
      assert.deepEqual(await selected(t.page), ['', 'Default']);
      await t.sort('Hits'); await t.list('fe');
      await t.sort('Default'); await t.list('ab');
      await t.page.click('.pagination a >> text="2"'); await t.page.waitForURL('**/cat?start=2');
      await t.page.reload(); await t.list('cd');
    }),
    scenario('pagination without an ordering is a normal page load', {}, async t => {
      await t.open(); await t.page.click('.pagination a >> text="2"'); await t.page.waitForURL('**/cat?start=2'); await t.list('cd');
      assert.deepEqual(t.lists, []); assert.equal(t.loads(), 2);
    }),
    scenario('old ordering and page leave the URL, filters stay', {}, async t => {
      await t.open('?filter=x%20y&orderby=hits&cc=p&start=2'); await t.list('dc');
      await t.sort('Title'); await t.list('ca');
      assert.equal(await t.search(), '/cat?filter=x%20y&cc=p');
      assert.match(t.lists[0], /filter=x%20y.*orderby=ralpha/);
      await t.open('?orderby=hits&cc=p'); await t.sort('Title'); await t.list('ca');
      assert.equal(await t.search(), '/cat');
    }),
    scenario('the last of two orderings wins', {slow: true}, async t => {
      await t.open(); await t.sort('Hits'); await t.sort('Title'); await t.list('ca');
      await t.page.waitForTimeout(600); await t.list('ca');
      assert.equal(await t.search(), '/cat');
    }),
    scenario('failed request: normal page load', {fail: true}, async t => {
      await t.open(); await t.sort('Hits'); await t.page.waitForURL('**/cat?orderby=hits*'); await t.list('fe');
    }),
    scenario('different page structure: normal page load', {broken: true}, async t => {
      await t.open(); await t.sort('Hits'); await t.page.waitForURL('**/cat?orderby=hits*'); await t.list('fe');
    }),
    scenario('with AJAX filtering', {filterAjax: true}, async t => {
      await t.open(); await t.sort('Hits'); await t.list('fe');
      assert.equal(await t.search(), '/cat'); assert.equal(t.lists.length, 1);
      await t.page.fill('[name=filter]', 'z'); await t.page.evaluate(() => adminFormPrepare(document.getElementById('adminForm'), 2));
      await t.page.waitForURL('**/cat?filter=z&orderby=hits*');
      await t.sort('Title'); await t.list('ca');
      assert.equal(await t.search(), '/cat?filter=z&cc=p'); assert.equal(t.lists.length, 3); assert.equal(t.loads(), 1);
    }),
    scenario('"Load more" works after an ordering', {loadMore: true}, async t => {
      await t.open(); await t.sort('Hits'); await t.list('fe');
      await t.page.click('#fc-load-more-btn'); await t.list('fedc');
      assert.equal(await t.search(), '/cat');
    }),
    scenario('page reload mode is unchanged', {mode: 0}, async t => {
      await t.open(); await t.sort('Hits'); await t.page.waitForURL('**/cat?orderby=hits&cc=p'); await t.list('fe');
      assert.deepEqual(t.lists, []);
    }),
  ]);
  await browser.close();
})().catch(e => { console.error(e); process.exitCode = 1; });
