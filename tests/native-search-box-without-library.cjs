'use strict';
// Search form with the "Words" box as a tag-style input (search_autocomplete = 2), using the real tmpl-common.js.
// The tag-style box is built by the select library. On a page that does not have it (it can be switched off for the
// front end, "loadfw_select2"), the hidden input must become a plain text box, or there is nothing to type in.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
(async () => {
  const browser = await chromium.launch({headless: true});
  try {
    const page = await browser.newPage(), errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const file = name => path.join(__dirname, '..', name);
    const fixture = with_library => `<!doctype html><html><head><meta charset="utf-8">
      <script>window.Joomla = {JText: {_: key => key}, Text: {_: key => key}}; window.jroot_url_fc = 'https://fixture.invalid/'; window.jbase_url_fc = '/';
        ${with_library ? 'window.fc_use_choicesjs = true;' : ''}</script>
      ${with_library ? '<script src="/choices.js"></script>' : ''}<script src="/tmpl-common.js"></script></head><body>
      <form id="searchForm" action="https://fixture.invalid/results" method="post">
        <input type="hidden" class="fc_index_complete_tlike fc_basic_complete" name="q" id="search_searchword" value="pasta" placeholder="Text Search">
        <input type="hidden" name="view" value="search">
        <button class="button_go" onclick="adminFormPrepare(this.form, 1);">Go</button>
        <span id="searchForm_submitWarn" style="display:none">changed</span>
      </form></body></html>`;
    const submitted = [];
    await page.route('https://fixture.invalid/**', route => {
      const url = new URL(route.request().url());
      if (url.pathname === '/choices.js') return route.fulfill({path: file('site/librairies/choicesjs/choices.min.js'), contentType: 'text/javascript'});
      if (url.pathname === '/tmpl-common.js') return route.fulfill({path: file('site/assets/js/tmpl-common.js'), contentType: 'text/javascript'});
      if (url.pathname.endsWith('/tasks/core.php')) return route.fulfill({contentType: 'application/json', body: JSON.stringify({Total: 0, Matches: []})});
      if (url.pathname === '/results') {
        submitted.push(new URLSearchParams(route.request().postData() || '').get('q'));
        return route.fulfill({contentType: 'text/html', body: '<main id="results"></main>'});
      }
      return route.fulfill({contentType: 'text/html', body: fixture(url.pathname !== '/plain')});
    });

    // No select library: a plain text box with the searched text in it, and the typed text is searched
    await page.goto('https://fixture.invalid/plain');
    assert.equal(await page.evaluate(() => typeof window.Choices + ' ' + typeof window.jQuery), 'undefined undefined', 'the fixture has a select library');
    const box = page.locator('#search_searchword');
    assert.equal(await box.getAttribute('type'), 'text', 'without a select library the Words box stays a hidden input');
    assert.ok(await box.isVisible(), 'the Words box can not be seen');
    assert.equal(await box.inputValue(), 'pasta', 'the searched text is not in the box');
    assert.equal(await page.locator('input[name=view]').getAttribute('type'), 'hidden', 'another hidden input of the form was changed');
    await box.fill('gardener tools');
    await page.locator('.button_go').click();
    await page.locator('#results').waitFor({state: 'attached'});
    assert.equal(submitted.pop(), 'gardener tools');

    // With the select library the hidden input stays hidden and the tag-style box is built, as before
    await page.goto('https://fixture.invalid/');
    await page.locator('.choices input.choices__input').waitFor();
    assert.equal(await page.locator('#search_searchword').getAttribute('type'), 'hidden', 'with the select library the hidden input must stay hidden');

    assert.deepEqual(errors, []);
    console.log('PASS: without a select library the tag-style Words box is a plain text box that can be typed in');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
