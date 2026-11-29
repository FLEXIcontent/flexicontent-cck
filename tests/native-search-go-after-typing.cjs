'use strict';
// Search form with the "Words" box as a plain text box and as a tag-style input (search_autocomplete = 2), using the
// real tmpl-common.js, Choices.js and the script that the search form adds for itself (site/views/search/tmpl/default_form.php).
// The "Filters changed" note must be shown while the visitor types in the box. When it only appears as the mouse goes
// down on "Go" (the box loses the focus then), it moves the button away under the mouse and the click is lost.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
(async () => {
  const browser = await chromium.launch({headless: true});
  try {
    const file = name => path.join(__dirname, '..', name);

    // The script of the search form, with the id of its form filled in
    const form_php = fs.readFileSync(file('site/views/search/tmpl/default_form.php'), 'utf8');
    const match = form_php.match(/\$js = '\r?\n( FlexiForm\.ready\(function\(\) \{[\s\S]*?\r?\n \}\);)';/);
    assert.ok(match, 'the script of the search form was not found');
    const form_js = match[1].replace(/'\.\$form_id\.'/g, 'searchForm');
    assert.ok(!form_js.includes('$'), 'the script of the search form has a PHP value that the test does not fill in');

    // The note is above the button, as in a narrow column: when it appears, the button moves down by its height
    const check = async (box, typing, label) => {
    const page = await browser.newPage(), errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const fixture = `<!doctype html><html><head><meta charset="utf-8">
      <script>window.Joomla = {JText: {_: key => key}, Text: {_: key => key}}; window.fc_use_choicesjs = true; window.jroot_url_fc = 'https://fixture.invalid/'; window.jbase_url_fc = '/';
        window.FlexiForm = {ready: fn => document.addEventListener('DOMContentLoaded', fn), clearSelect: () => {}};</script>
      <script src="/choices.js"></script><script src="/tmpl-common.js"></script></head><body style="margin:0">
      <form id="searchForm" action="https://fixture.invalid/results" method="post" style="width:300px">
        ${box}
        <span id="searchForm_submitWarn" style="display:none; width:300px; height:120px;">changed</span>
        <div><button class="button_go" style="height:40px" onclick="adminFormPrepare(this.form, 1);">Go</button></div>
      </form><script>${form_js}</script></body></html>`;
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
      return route.fulfill({contentType: 'text/html', body: fixture});
    });

    await page.goto('https://fixture.invalid/');
    await page.locator(typing).waitFor();
    const note = page.locator('#searchForm_submitWarn'), go = page.locator('.button_go');
    assert.ok(!(await note.isVisible()), 'the note is shown before anything was changed');

    await page.locator(typing).click();
    await page.keyboard.type('gardener', {delay: 20});
    assert.ok(await note.isVisible(), 'the note is not shown while typing in ' + label);

    // One press and release of the mouse on the place where "Go" is, as a visitor does it
    const place = await go.boundingBox();
    await page.mouse.move(place.x + place.width / 2, place.y + place.height / 2);
    await page.mouse.down();
    await page.waitForTimeout(100);
    assert.equal(Math.round((await go.boundingBox()).y), Math.round(place.y), 'Go moved while the mouse was down on it, after typing in ' + label);
    await page.mouse.up();
    await page.locator('#results').waitFor({state: 'attached', timeout: 3000});
    assert.equal(submitted.pop(), 'gardener', 'one click on Go did not search the text typed in ' + label);

    assert.deepEqual(errors, []);
    await page.close();
    };

    await check('<input type="text" class="fc_text_filter" name="q" id="search_searchword" value="">', '#search_searchword', 'the plain text box');
    await check('<input type="hidden" class="fc_index_complete_tlike fc_basic_complete" name="q" id="search_searchword" value="">', '.choices input.choices__input', 'the tag-style box');
    console.log('PASS: one click on Go searches the text typed in the plain and in the tag-style Words box');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
