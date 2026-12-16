'use strict';
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const read = file => fs.readFileSync(path.join(__dirname, '..', file), 'utf8');

(async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    const registration = read('plugins/system/flexisystem/flexisystem.php')
      .split('\n').find(line => line.includes("registerAndUseScript('plg_system_flexisystem.validate'"));
    const defer = /'defer'\s*=>\s*true/.test(registration) ? 'defer' : '';
    await page.route('https://fixture.invalid/**', route => {
      const file = new URL(route.request().url()).pathname;
      if (file !== '/') return route.fulfill({contentType: 'text/javascript', body: read('site/assets/js' + file)});
      return route.fulfill({contentType: 'text/html', body: `
        <script>window.Joomla = {Text: {_: key => key}};</script>
        <script defer src="/form-utils.js"></script><script ${defer} src="/validate.js"></script>
        <form class="form-validate"><input id="field" pattern="[A-Z]{2}"></form>`});
    });
    await page.goto('https://fixture.invalid/');
    assert.deepEqual(errors, []);
    const outcomes = await page.evaluate(() => ['a', 'AB', ''].map(value => {
      const field = document.getElementById('field');
      field.value = value;
      return document.formvalidator.validate(field);
    }));
    assert.deepEqual(outcomes, [false, true, true]);
  } finally {
    await browser.close();
  }
})().catch(e => { console.error(e); process.exitCode = 1; });
