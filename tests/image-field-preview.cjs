// Image field of the item form: the preview of an assigned image stays visible when the uploader starts, an empty value shows the drop area.
// Run: NODE_PATH=<folder with playwright> node tests/image-field-preview.cjs
const {chromium} = require('playwright'), assert = require('node:assert/strict'), path = require('node:path');
const root = path.resolve(__dirname, '..');
const empty = 'data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=';
const image = 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%225%22 height=%225%22/%3E';
const row = (n, stored, selected) => `<div class="fcfieldval_container"><div class="fc-image-card">
	<input type="hidden" class="originalname" value="${stored}"><input type="hidden" class="existingname" value="${selected}">
	<input id="custom_gallery_${n}" class="hasvalue" value="${stored || selected ? 1 : ''}">
	<div><div id="up_${n}" data-tagid-prefix="up_" class="fc_file_uploader fc_auto_uploader" style="display:none"></div></div>
	<div class="fcfield_preview_box"${stored || selected ? '' : ' style="display:none"'}><button type="button" class="fc-image-preview-button"><img class="fc_preview_thumb" width="50" height="50" src="${stored || selected ? image : empty}"></button></div>
</div></div>`;
(async () => {
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage(), errors = [];
		page.on('pageerror', error => errors.push(error.message));
		await page.setContent(`<div id="flexicontent">${row(0, 'stored.webp', '')}${row(1, '', 'selected.webp')}${row(2, '', '')}</div>`);
		await page.evaluate(() => { window.Joomla = {Text: {_: s => s}, JText: {_: s => s}, getOptions: () => ({})}; });
		await page.addStyleTag({path: path.join(root, 'site/assets/css/fc-uploader.css')});
		for (const file of ['form-utils', 'native-field-controls', 'fc-upload-transport', 'fc-uploader', 'media-field-controls']) {
			await page.addScriptTag({path: path.join(root, `site/assets/js/${file}.js`)});
		}
		await page.addScriptTag({path: path.join(root, 'plugins/flexicontent_fields/image/js/form.js')});
		await page.evaluate(() => {
			window.up_ = new FlexiUploader.Uploader({tag_id: 'up_', action: '/upload', upload_maxcount: 1, autostart_on_select: true, extensions: ['webp']});
			for (const n of [0, 1, 2]) fcfield_image.showUploader('gallery_' + n, 'gallery');
		});
		const visible = selector => page.locator(selector).evaluateAll(nodes => nodes.map(node => node.getClientRects().length > 0));
		assert.deepEqual(await visible('.fcfield_preview_box'), [true, true, false], 'previews: stored, newly selected, empty');
		assert.deepEqual(await visible('.fc-upload-drop'), [false, false, true], 'drop areas');
		assert.deepEqual(errors, []);
		console.log('OK');
	} finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
