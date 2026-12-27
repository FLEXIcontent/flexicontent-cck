// Search scope selector of the managers: nothing moves when Choices.js replaces the SELECT.
// Run: NODE_PATH=<folder with playwright> node tests/search-scope-layout.cjs
const {chromium} = require('playwright'), assert = require('node:assert/strict'), path = require('node:path'), fs = require('node:fs');
const root = path.resolve(__dirname, '..');
const styles = rtl => [
	'site/assets/css/config.css', `admin/assets/css/flexicontentbackend${rtl ? '_rtl' : ''}.css`, 'admin/assets/css/fc_type_tabs.css',
	'site/librairies/choicesjs/choices.min.css', 'site/assets/css/flexi_choices.css',
];
(async () => {
	const browser = await chromium.launch();
	try {
		for (const rtl of [false, true]) for (const type of ['fc-mh-items', '']) for (const width of [1280, 390]) {
			const name = [rtl ? 'rtl' : 'ltr', type || 'other managers', width].join(', ');
			const page = await browser.newPage({viewport: {width, height: 500}});
			await page.setContent(`<!doctype html><html dir="${rtl ? 'rtl' : 'ltr'}"><body class="admin"><div id="flexicontent" class="flexicontent"><form>
				<div id="fc-managers-header" class="${type}"><div class="fc-filter-head-box filter-search nowrap_box"><div class="btn-group" style="display:flex">
				<select id="scope" name="scope" class="use_select2_lib fc_is_selarrow"><option disabled>Search inside</option><option value="1" selected>Title</option><option value="2">Description</option></select>
				<input type="text" id="search" class="fcfield_textval" placeholder="Title"><button type="button" class="btn">Go</button>
				</div></div></div></form></div></body></html>`);
			for (const file of styles(rtl)) await page.addStyleTag({content: fs.readFileSync(path.join(root, file), 'utf8').replace(/^@import[^;]*;/gm, '')});
			const box = () => page.evaluate(() => {
				const r = s => { const b = document.querySelector(s).getBoundingClientRect(); return [b.x, b.y, b.width, b.height].map(Math.round); };
				return {group: r('.btn-group'), search: r('#search'), scope: r(document.querySelector('.choices') ? '.choices' : '#scope')};
			});
			const before = await box();
			if (process.env.SHOTS) await page.screenshot({path: `${process.env.SHOTS}/${rtl ? 'rtl' : 'ltr'}-${type || 'other'}-${width}-a.png`, clip: {x: 0, y: 0, width, height: 70}});
			await page.addScriptTag({path: path.join(root, 'site/librairies/choicesjs/choices.min.js')});
			await page.evaluate(() => new Choices('#scope', {searchEnabled: false, shouldSort: false, itemSelectText: ''}));
			const after = await box();
			if (process.env.SHOTS) await page.screenshot({path: `${process.env.SHOTS}/${rtl ? 'rtl' : 'ltr'}-${type || 'other'}-${width}-b.png`, clip: {x: 0, y: 0, width, height: 70}});
			console.log(name, JSON.stringify(before), JSON.stringify(after));
			if (!process.env.NO_ASSERT) assert.deepEqual([before.search, before.group, before.scope[2]], [after.search, after.group, after.scope[2]], name);
			await page.close();
		}
		console.log('OK');
	} finally { await browser.close(); }
})().catch(e => { console.error(e.message); process.exitCode = 1; });
