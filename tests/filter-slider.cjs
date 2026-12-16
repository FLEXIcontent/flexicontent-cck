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
    await page.route('https://fixture.invalid/**', r => r.fulfill({contentType: 'text/html', body: '<main></main>'}));
    await page.goto('https://fixture.invalid/site/news/items');
    const name = 'fc_active_TabSlidePage';
    await page.evaluate(name => {
      window.Joomla = {getOptions: () => ({root: '/site'})};
      document.cookie = name + '=%7B%7D; path=/site/news';
    }, name);
    const tpl = read('site/tmpl_common/listings_filter_form.php');
    const script = tpl.includes('/filter-sliders.js') ? read('site/assets/js/filter-sliders.js')
      : tpl.split('addScriptDeclaration("').find(s => s.includes('function readActiveSlides')).split('");')[0]
          .replace(/" \. \$ff_slider_tagid \."/g, 'fcfilter_form_slider1');
    await page.addScriptTag({content: script});
    const toggle = type => page.evaluate(type => {
      document.querySelector('main').innerHTML =
        '<div id="fcfilter_form_slider1"><div class="collapse" id="fcfilter_form_slider1_filters_slide"></div></div>';
      document.querySelector('.collapse').dispatchEvent(new Event(type + '.bs.collapse', {bubbles: true}));
    }, type);
    const cookies = async () => (await page.context().cookies()).filter(c => c.name === name);
    await toggle('shown');
    const state = await cookies();
    assert.deepEqual(state.map(c => c.path), ['/site']);
    assert.equal(JSON.parse(decodeURIComponent(state[0].value)).fcfilter_form_slider1, 'fcfilter_form_slider1_filters_slide');
    await toggle('hidden');
    assert.deepEqual(JSON.parse(decodeURIComponent((await cookies())[0].value)), {});
  } finally {
    await browser.close();
  }
})().catch(e => { console.error(e); process.exitCode = 1; });
