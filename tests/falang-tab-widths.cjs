// Exercise the distributed LTR and RTL rules, including the flat layout's 600px input cap.
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');

(async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        for (const sheet of ['admin/assets/css/flexicontentbackend', 'site/assets/css/flexicontent', 'site/assets/css/flexi_shared']) {
            for (const rtl of [false, true]) {
                const file = sheet + (rtl ? '_rtl' : '') + '.css';
                await page.setContent('<!doctype html><html dir="' + (rtl ? 'rtl' : 'ltr') + '"><style>' +
                    '#flexicontent form input.fcfield_textval {max-width:600px} input,textarea{width:100%}' +
                    '</style><div id="flexicontent"><form><div class="fc-tabbed-field-box" style="width:960px;box-sizing:border-box">' +
                    '<input class="fcfield_textval" id="title"><input class="fcfield_textval" id="alias">' +
                    '<textarea id="metadata"></textarea></div><input class="fcfield_textval" id="other"></form></div>');
                await page.addStyleTag({path: path.join(__dirname, '..', file)});
                const widths = await page.evaluate(() => {
                    const box = document.querySelector('.fc-tabbed-field-box');
                    return {box: box.clientWidth, fields: [...box.children].map(el => el.getBoundingClientRect().width),
                        outside: getComputedStyle(document.querySelector('#other')).maxWidth};
                });
                assert.ok(widths.box > 600, file + ': fixture must be wider than the old cap');
                for (const width of widths.fields) {
                    assert.ok(Math.abs(width - widths.box) < 1, file + ': field ' + width + ' vs container ' + widths.box);
                }
                assert.equal(widths.outside, '600px', file + ': unrelated input changed');
            }
        }
        console.log('FaLang tab widths passed in all six stylesheets');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
