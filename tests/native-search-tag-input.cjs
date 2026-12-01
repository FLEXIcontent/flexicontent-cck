'use strict';
// Search form with the "Words" box as a tag-style input (search_autocomplete = 2), using the real tmpl-common.js and Choices.js:
// "Go" must search the picked words and also the text that was typed but not picked from the suggestions.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
(async () => {
  const browser = await chromium.launch({headless: true});
  try {
    const page = await browser.newPage(), errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const file = name => path.join(__dirname, '..', name);
    const fixture = `<!doctype html><html><head><meta charset="utf-8">
      <script>window.Joomla = {JText: {_: key => key}, Text: {_: key => key}}; window.fc_use_choicesjs = true; window.jroot_url_fc = 'https://fixture.invalid/'; window.jbase_url_fc = '/';</script>
      <script src="/choices.js"></script><script src="/tmpl-common.js"></script></head><body>
      <form id="searchForm" action="https://fixture.invalid/results" method="post">
        <input type="hidden" class="fc_index_complete_tlike fc_basic_complete" name="q" id="search_searchword" value="">
        <button class="button_go" onclick="adminFormPrepare(this.form, 1);">Go</button>
        <span id="searchForm_submitWarn" style="display:none">changed</span>
      </form></body></html>`;
    const submitted = [];
    await page.route('https://fixture.invalid/**', route => {
      const url = new URL(route.request().url());
      if (url.pathname === '/choices.js') return route.fulfill({path: file('site/librairies/choicesjs/choices.min.js'), contentType: 'text/javascript'});
      if (url.pathname === '/tmpl-common.js') return route.fulfill({path: file('site/assets/js/tmpl-common.js'), contentType: 'text/javascript'});
      if (url.pathname.endsWith('/tasks/core.php')) {
        // The index knows "gardener" and "landscape": suggestions are the index words that start with the typed text
        const words = ['gardener', 'landscape'].filter(word => word.startsWith(url.searchParams.get('text')));
        return route.fulfill({contentType: 'application/json', body: JSON.stringify({Total: words.length, Matches: words.map(word => ({id: word, text: word}))})});
      }
      if (url.pathname === '/results') {
        submitted.push({q: url.searchParams.get('q'), posted: new URLSearchParams(route.request().postData() || '').get('q')});
        return route.fulfill({contentType: 'text/html', body: '<main id="results"></main>'});
      }
      return route.fulfill({contentType: 'text/html', body: fixture});
    });

    const open = async () => {
      await page.goto('https://fixture.invalid/');
      await page.locator('.choices input.choices__input').waitFor();
    };
    const type = async text => { await page.locator('.choices input.choices__input').click(); await page.keyboard.type(text, {delay: 20}); };
    const words = () => page.evaluate(() => document.getElementById('search_searchword').value);
    const go = async () => {
      await page.locator('.button_go').click();
      await page.locator('#results').waitFor({state: 'attached'});
      return submitted.pop();
    };

    // Typed, not picked: the typed text is searched
    await open();
    await type('gardener');
    await page.locator('.choices__list--dropdown .choices__item--choice', {hasText: 'gardener'}).waitFor();
    assert.equal(await words(), 'gardener', 'typed text is not in the submitted field');
    assert.deepEqual(await go(), {q: 'gardener', posted: 'gardener'});

    // A word that the index does not know is searched too
    await open();
    await type('zzqq');
    assert.deepEqual(await go(), {q: 'zzqq', posted: 'zzqq'});

    // Picking a suggestion replaces the typed text by the picked word, more typed text is added after it
    await open();
    await type('gard');
    await page.locator('.choices__list--dropdown .choices__item--choice', {hasText: 'gardener'}).click();
    assert.equal(await words(), 'gardener', 'the typed text stayed in the value after picking a suggestion');
    await type('land');
    assert.equal(await words(), 'gardener land');
    assert.deepEqual(await go(), {q: 'gardener land', posted: 'gardener land'});

    // Text that was removed again is not searched, and typing a picked word again does not repeat it
    await open();
    await type('gard');
    for (let i = 0; i < 4; i++) await page.keyboard.press('Backspace');
    assert.equal(await words(), '');
    await type('gardener');
    await page.locator('.choices__list--dropdown .choices__item--choice', {hasText: 'gardener'}).click();
    await type('gardener');
    assert.equal(await words(), 'gardener');
    for (let i = 0; i < 8; i++) await page.keyboard.press('Backspace');
    await page.locator('.choices__list--multiple .choices__item button').click();
    assert.equal(await words(), '', 'a removed word is still submitted');
    assert.deepEqual(await go(), {q: null, posted: ''});

    assert.deepEqual(errors, []);
    console.log('PASS: the tag-style search box submits the picked words and the text that was typed but not picked');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
