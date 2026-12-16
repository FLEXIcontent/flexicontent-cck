// Exercise the language tool with the installed backend CSS and the controller's actual button markup.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');

const read = name => fs.readFileSync(path.join(__dirname, '../admin', name), 'utf8');
const source = read('views/flexicontent/tmpl/language.php');
const script = source.match(/<script>[\s\S]*?<\/script>/)[0]
    .replace(/<\?php echo \\Joomla\\CMS\\Session\\Session::getFormToken\(\);\?>/g, 'TOKEN');
assert.ok(!script.includes('<?php'));
const styles = source.match(/<style>[\s\S]*?<\/style>/)[0];
const button = read('controllers/flexicontent.raw.php').match(/<input id="missing"[^>]+?value="/);
assert.ok(button, 'The list response needs a replacement button, not just CSS');
const missing = button[0] + 'Add missing">';
const html = '<!doctype html><style>' + read('assets/css/flexicontentbackend.css') + '</style>' + styles +
    '<form id="adminForm" class="lang_submit">' +
    '<select id="lang"><option>en-GB</option><option>fr-FR</option></select>' +
    '<input id="myname" value="Ana &amp; Co"><input id="myemail" value="ana@example.invalid">' +
    '<input id="website" value="https://example.invalid/?x=1&amp;y=2"><textarea id="message">Hello world</textarea>' +
    '<input id="archive" type="button" value="Archive"><div id="log">Complete</div></form>' + script;

(async () => {
    const browser = await chromium.launch({headless: true});
    try {
        const page = await browser.newPage();
        page.setDefaultTimeout(5000);
        const errors = [], requests = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', async route => {
            const request = route.request();
            if (request.isNavigationRequest()) return route.fulfill({contentType: 'text/html', body: html});
            if (!request.url().includes('createlanguagepack')) return route.abort();
            const data = Object.fromEntries(new URLSearchParams(request.postData()));
            requests.push({method: request.method(), url: new URL(request.url()).search, data});
            if (data.message === 'fail') return route.fulfill({status: 403, body: 'Forbidden'});
            const body = '<h3>' + (data.method || 'list') + ' ' + data.code + '</h3>'
                + (!data.method && data.code === 'fr-FR' ? missing : '');
            return route.fulfill({contentType: 'text/html', body});
        });
        await page.goto('https://fixture.invalid/administrator/');
        const verify = async (heading, data) => {
            await page.getByRole('heading', {name: heading}).waitFor();
            assert.deepEqual(requests.shift(), {
                method: 'POST',
                url: '?option=com_flexicontent&tmpl=component&format=raw&task=flexicontent.createlanguagepack',
                data: {TOKEN: '1', code: 'fr-FR', ...data}
            });
        };
        await page.selectOption('#lang', 'fr-FR');
        await verify('list fr-FR', {});
        await page.click('#missing');
        await verify('create fr-FR', {method: 'create'});
        assert.equal(await page.locator('#missing').count(), 0);
        await page.click('#archive');
        await verify('zip fr-FR', {method: 'zip', name: 'Ana & Co', email: 'ana@example.invalid',
            web: 'https://example.invalid/?x=1&y=2', message: 'Hello world'});
        await page.fill('#message', 'fail');
        await page.click('#archive');
        await page.getByText('403 Forbidden').waitFor();
        assert.equal(await page.locator('#archive').isEnabled(), true);
        assert.equal(await page.locator('#lang').isEnabled(), true);
        assert.equal(await page.evaluate(() => typeof jQuery), 'undefined');
        assert.deepEqual(errors, []);
        console.log('PASS: list, create, archive and refused request without jQuery');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exit(1); });
