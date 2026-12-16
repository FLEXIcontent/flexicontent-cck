'use strict';
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
(async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    await page.setContent(`<div class="mod_flexifilter_wrap"><div class="fcfilter_form_outer fc_filter_box">
      <div class="fc_filter_html"><input class="fc_text_filter">
        <div class="field-calendar"><div class="input-group"><input class="fc_field_filter"><button>Date</button></div></div>
      </div><div class="fc_filter_buttons_box"><button>Search</button></div></div></div>`);
    await page.addStyleTag({path: path.resolve(__dirname, '../site/assets/css/flexi_filters.css')});
    await page.addStyleTag({content: ':root{--filts-inp-height:60px;--fc-filter-min-width:175px}'});
    assert.deepEqual(await page.locator('input, button').evaluateAll(nodes => nodes.map(n => n.offsetHeight)), [60, 60, 60, 60]);
    assert.equal(await page.locator('.fc_text_filter').evaluate(n => getComputedStyle(n).minWidth), '175px');
  } finally {
    await browser.close();
  }
})().catch(e => { console.error(e); process.exitCode = 1; });
