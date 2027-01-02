'use strict';
// The open list of the items module's "select" layout must be visible below the module, also above another module and a form
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const read = file => fs.readFileSync(path.resolve(__dirname, '..', file), 'utf8');
(async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    const choices = Array.from({length: 6}, (_, n) => `<div class="choices__item choices__item--choice">Item ${n}</div>`).join('');
    const module = state => `<div class="select mod_flexicontent_wrapper mod_flexicontent_wrap"><form class="mod_flexicontent">
      <div class="choices fc-choices-outer ${state}" data-type="select-one"><div class="choices__inner">Please select</div>
      <div class="choices__list choices__list--dropdown ${state && 'is-active'}"><div class="choices__list">${choices}</div></div></div></form></div>`;
    await page.setContent(`<main style="width:300px">${module('is-open')}${module('')}<button style="position:relative;z-index:2;width:100%;height:60px">Log in</button></main>`);
    // The order in which the module adds its files
    for (const file of ['site/librairies/choicesjs/choices.min.css', 'site/assets/css/flexi_choices.css',
      'modules/mod_flexicontent/tmpl/select/select.css', 'modules/mod_flexicontent/tmpl_common/module.css']) await page.addStyleTag({content: read(file)});
    const covered = await page.evaluate(() => {
      const items = [...document.querySelectorAll('.is-active .choices__item')];
      const last = items.at(-1).getBoundingClientRect(), button = document.querySelector('button').getBoundingClientRect();
      if (last.bottom <= button.top) return 'The list must reach the button, or this test proves nothing';
      return items.filter(item => {
        const box = item.getBoundingClientRect();
        return document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2) !== item;
      }).map(item => item.textContent);
    });
    assert.deepEqual(covered, [], 'Every choice of the open list must be visible and clickable');
  } finally {
    await browser.close();
  }
})().catch(e => { console.error(e); process.exitCode = 1; });
