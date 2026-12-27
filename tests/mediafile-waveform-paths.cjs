// Media File field of the item form: where the waveform previews are looked for, for saved values (PHP) and for a file just picked (JS).
// Previews of external URLs are in the common audio_preview folder of the site, previews of local files are next to the file.
// Run: NODE_PATH=<folder with playwright> node tests/mediafile-waveform-paths.cjs
const {chromium} = require('playwright'), assert = require('node:assert/strict'), path = require('node:path');
const {execFileSync} = require('node:child_process');
const root = path.resolve(__dirname, '..');
const cases = [
	['external URL', {url: '1', filename: 'https://files.example.com/sounds/o_1/i_2/Chat-Pop.wav'}, 'audio_preview/Chat-Pop'],
	['external URL without the url flag', {url: '0', filename: '//files.example.com/a/Chat-Pop.mp3'}, 'audio_preview/Chat-Pop'],
	['local file', {url: '0', filename: 'Chat-Pop.wav'}, 'audio_preview/Chat-Pop'],
	['local file in a sub-folder', {url: '0', filename: 'sounds/new/Chat-Pop.wav'}, 'sounds/new/audio_preview/Chat-Pop'],
];
// Runs the real lines of a form layout, from the file extension up to the peaks path
const php = `
class flexicontent_upload { static function getExt($f) { return pathinfo($f, PATHINFO_EXTENSION); } }
if (!preg_match('/\\$ext = strtolower\\(.*?waveform_peaks = [^\\n]+/s', file_get_contents($argv[1]), $m)) { fwrite(STDERR, 'layout code not found'); exit(1); }
$file_data = (object) json_decode($argv[2], true);
eval($m[0]);
echo json_encode([$file_data->waveform_preview, $file_data->waveform_peaks]);`;
(async () => {
	for (const layout of ['field_InlineBoxes', 'field_Table']) {
		for (const [name, file, expected] of cases) {
			const out = execFileSync('php', ['-r', php, '--', path.join(root, `plugins/flexicontent_fields/mediafile/tmpl/${layout}.php`), JSON.stringify(file)], {encoding: 'utf8'});
			assert.deepEqual(JSON.parse(out), [expected + '.mp3', expected + '.json'], `${layout}: ${name}`);
		}
	}
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage(), errors = [];
		page.on('pageerror', error => errors.push(error.message));
		await page.setContent('<div id="flexicontent"><div class="fcfieldval_container"><input class="fc_filedata_txt" id="custom_audio_0_file-data-txt"><input type="hidden" class="fc-file-id" id="custom_audio_0_file-id"></div></div>');
		await page.evaluate(() => { window.Joomla = {Text: {_: s => s}, JText: {_: s => s}, getOptions: () => ({})}; });
		for (const file of ['site/assets/js/form-utils.js', 'site/assets/js/native-field-controls.js', 'site/assets/js/media-field-controls.js', 'plugins/flexicontent_fields/mediafile/js/form.js']) {
			await page.addScriptTag({path: path.join(root, file)});
		}
		for (const [name, file, expected] of cases) {
			const found = await page.evaluate(file => {
				// The callback that the field passes to the shared code when a file is picked
				const assign = FlexiMediaField.assignFile;
				let callback;
				FlexiMediaField.assignFile = (...args) => { callback = args[5]; };
				fcfield_mediafile.assignFile('custom_audio_0', file, 1, 'audio');
				FlexiMediaField.assignFile = assign;
				const box = document.querySelector('.fcfieldval_container'), input = box.querySelector('.fc_filedata_txt');
				callback(box, input, file, 'audio');
				return [input.dataset.wfpreview, input.dataset.wfpeaks];
			}, {id: 5, secure: '0', ...file});
			assert.deepEqual(found, [expected + '.mp3', expected + '.json'], `picked file: ${name}`);
		}
		assert.deepEqual(errors, []);
		console.log('OK');
	} finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
