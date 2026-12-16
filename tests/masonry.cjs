'use strict';
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const read = file => fs.readFileSync(path.resolve(__dirname, '..', file), 'utf8');
(async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    await page.setContent('<main><article style="height:40px"></article></main>');
    await page.evaluate(() => {
      window.layouts = [];
      window.Masonry = class {
        getItemElements() { return document.querySelectorAll('article'); }
        layout() { layouts.push(document.querySelector('article').offsetHeight); }
      };
    });
    const loader = read('site/classes/helpers/html.php');
    const beforeManualReturn = loader.split('if ( !$load_frameworks[$framework] ) return false;')[0];
    if (beforeManualReturn.includes('/masonry-layout.js')) {
      await page.addScriptTag({content: read('site/assets/js/masonry-layout.js')});
    }
    await page.evaluate(() => {
      const grid = document.querySelector('main');
      if (window.fcCreateMasonry) fcCreateMasonry(grid);
      else new Masonry(grid);
    });
    const heights = await page.evaluate(async () => {
      const frame = () => new Promise(resolve => requestAnimationFrame(resolve));
      for (const h of [160, 40]) {
        document.querySelector('article').style.height = h + 'px';
        await frame(); await frame(); await frame();
      }
      return layouts;
    });
    assert.ok(heights.includes(160) && heights.at(-1) === 40, 'Late tile changes must trigger reflow in manual mode');
    for (const layout of ['grid', 'faq']) assert.match(read('site/templates/' + layout + '/category_items.php'), /fcCreateMasonry/);
  } finally {
    await browser.close();
  }
})().catch(e => { console.error(e); process.exitCode = 1; });
