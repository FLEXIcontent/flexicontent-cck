'use strict';
// Item form with controls that a template or another extension added: a "multiple" file input (e.g. a gallery
// uploader) and a "multiple" email input. Only a select has selectedOptions, so reading the value of these inputs
// as a list of options threw an error in the real form-utils.js / validate.js and the form could not be saved.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
(async () => {
  const browser = await chromium.launch({headless: true});
  try {
    const page = await browser.newPage(), errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const file = name => path.join(__dirname, '..', name);
    await page.route('https://fixture.invalid/**', route => route.fulfill({contentType: 'text/html', body: `<!doctype html><html><head><meta charset="utf-8"></head><body>
      <div id="system-message-container"></div>
      <form id="adminForm" name="adminForm" action="/save" method="post" class="form-validate">
        <label for="title">Title</label><input id="title" name="title" class="required" value="Sample">
        <input type="file" id="gallery-upload" multiple>
        <input type="email" id="notify" name="notify" multiple value="a@fixture.invalid, b@fixture.invalid">
        <label for="colours">Colours</label>
        <select id="colours" name="colours[]" multiple class="required"><option value="1">Red</option><option value="2">Blue</option></select>
        <label for="size">Size</label>
        <select id="size" name="size"><option value="s">Small</option><option value="m" selected>Medium</option></select>
      </form></body></html>`}));
    await page.goto('https://fixture.invalid/');
    await page.evaluate(() => { window.Joomla = {Text: {_: key => key}, renderMessages: messages => { window.shown = messages; }}; });
    await page.addScriptTag({path: file('site/assets/js/form-utils.js')});
    await page.addScriptTag({path: file('site/assets/js/validate.js')});
    await page.waitForFunction(() => !!document.formvalidator);
    assert.equal(await page.evaluate(() => typeof window.jQuery), 'undefined');

    // Values: a list for a multiple select only
    assert.deepEqual(await page.evaluate(() => ['gallery-upload', 'notify', 'colours', 'size', 'missing'].map(id => FlexiForm.value(document.getElementById(id)))),
      ['', 'a@fixture.invalid,b@fixture.invalid', [], 'm', '']);

    // The required multiple select is still checked, and the other controls do not stop the check
    const save = () => page.evaluate(() => document.formvalidator.isValid(document.forms.adminForm));
    assert.equal(await save(), false, 'an empty required multiple select must stop the save');
    assert.equal(await page.locator('#colours').getAttribute('aria-invalid'), 'true');
    assert.equal(await page.locator('#gallery-upload').getAttribute('aria-invalid'), 'false');
    await page.locator('#colours').selectOption(['1', '2']);
    assert.deepEqual(await page.evaluate(() => FlexiForm.value(document.getElementById('colours'))), ['1', '2']);
    assert.equal(await save(), true, 'the form with a multiple file input and a multiple email input must be valid');

    // Changing such a control runs the same check (the listener that the form attaches)
    await page.locator('#notify').fill('c@fixture.invalid');
    await page.locator('#notify').blur();
    await page.locator('#gallery-upload').setInputFiles([
      {name: 'one.png', mimeType: 'image/png', buffer: Buffer.from('1')},
      {name: 'two.png', mimeType: 'image/png', buffer: Buffer.from('2')},
    ]);
    assert.equal(await save(), true, 'the form must stay valid after files were chosen');

    assert.deepEqual(errors, []);
    console.log('PASS: a form with "multiple" file and email inputs can be validated and saved');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
