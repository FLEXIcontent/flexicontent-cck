const assert = require('node:assert/strict');
const {join} = require('node:path');
const {chromium} = require('playwright');

const root = join(__dirname, '..');
const origin = 'http://media-fixture.test';

function tone() {
  const samples = 16000;
  const bytes = Buffer.alloc(44 + 2 * samples);
  bytes.write('RIFF');
  bytes.writeUInt32LE(bytes.length - 8, 4);
  bytes.write('WAVEfmt ', 8);
  bytes.writeUInt32LE(16, 16);
  bytes.writeUInt16LE(1, 20);
  bytes.writeUInt16LE(1, 22);
  bytes.writeUInt32LE(8000, 24);
  bytes.writeUInt32LE(16000, 28);
  bytes.writeUInt16LE(2, 32);
  bytes.writeUInt16LE(16, 34);
  bytes.write('data', 36);
  bytes.writeUInt32LE(samples * 2, 40);
  for (let i = 0; i < samples; i++) bytes.writeInt16LE(Math.round(16000 * Math.sin(i * Math.PI / 10)), 44 + i * 2);
  return bytes;
}

function layout(peaks) {
  return `
    <div id="fc_mediafile_controls_track_0">
      <button class="loadBtn" hidden>Load</button>
      <button class="playBtn">Play</button>
      <button class="pauseBtn" style="display:none">Pause</button>
      <button class="stopBtn" style="display:none">Stop</button>
    </div>
    <div id="fc_mediafile_audio_spectrum_box_track_0" class="fc_mediafile_audio_spectrum_box"
         data-fc_tagid="track-0" data-fc_fname="music">
      <div id="fcview_track-0_file-data-txt" data-wfpreview="tone.wav" data-wfpeaks="${peaks}"></div>
      <div class="fc_mediafile_audio_spectrum_progressbar"><div class="barText"></div><div class="bar"></div></div>
      <div id="fc_mediafile_audio_spectrum_track_0" style="width:400px;height:128px"></div>
    </div>`;
}

async function test() {
  const browser = await chromium.launch({headless: true});
  try {
    for (const peaks of ['valid.json', 'missing.json', '']) {
      const page = await browser.newPage();
      const errors = [];
      const requestedPeaks = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/') return route.fulfill({contentType: 'text/html', body: layout(peaks)});
        if (url.pathname === '/tracks/tone.wav') return route.fulfill({contentType: 'audio/wav', body: tone()});
        requestedPeaks.push(url.pathname + url.search);
        if (url.pathname === '/tracks/valid.json') return route.fulfill({json: {data: [-1, 1, -0.6, 0.6, -1, 1]}});
        return route.fulfill({status: 404});
      });
      await page.goto(origin);
      for (const file of ['site/assets/js/form-utils.js', 'site/librairies/wavesurfer/wavesurfer.min.js', 'plugins/flexicontent_fields/mediafile/js/view.js']) {
        await page.addScriptTag({path: join(root, file)});
      }
      await page.evaluate(() => {
        audio_spectrum_conf.music = {waveColor: '#246', progressColor: '#48a'};
        fcview_mediafile_base_url.music = '/tracks';
        new fc_Waveform_LazyLoad(document.body);
      });
      await page.waitForFunction(() => window.audio_spectrum_arr.length === 1);
      if (peaks === 'valid.json') {
        await page.waitForFunction(() => audio_spectrum_arr[0].loaded && audio_spectrum_arr[0]._saved_peaks_.length > 2);
      }
      await page.getByRole('button', {name: 'Play'}).click();
      await page.waitForFunction(() => audio_spectrum_arr[0].isPlaying());
      await page.locator('#fc_mediafile_audio_spectrum_track_0').locator('canvas').first().waitFor({state: 'visible'});
      await page.getByRole('button', {name: 'Pause'}).click();
      assert.equal(await page.evaluate(() => audio_spectrum_arr[0].isPlaying()), false);
      assert.equal(await page.evaluate(() => typeof window.jQuery), 'undefined');
      assert.deepEqual(requestedPeaks, peaks ? ['/tracks/' + peaks + '?format=json'] : []);
      assert.deepEqual(errors, []);
      await page.close();
    }
    // Peaks with a duration: the waveform is drawn before the audio file answers, and a missing file is reported on Play
    for (const missing of [false, true]) {
      const page = await browser.newPage();
      const errors = [];
      let release;
      const held = new Promise(resolve => { release = resolve; });
      let audioRequests = 0;
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/') return route.fulfill({contentType: 'text/html', body: layout('valid.json')});
        if (url.pathname === '/tracks/valid.json') {
          return route.fulfill({json: {sample_rate: 8000, samples_per_pixel: 4000, length: 4, data: [-1, 1, -0.6, 0.6, -1, 1, -0.5, 0.5]}});
        }
        audioRequests++;
        await held;
        return missing ? route.fulfill({status: 404}) : route.fulfill({contentType: 'audio/wav', body: tone()});
      });
      await page.goto(origin);
      for (const file of ['site/assets/js/form-utils.js', 'site/librairies/wavesurfer/wavesurfer.min.js', 'plugins/flexicontent_fields/mediafile/js/view.js']) {
        await page.addScriptTag({path: join(root, file)});
      }
      await page.evaluate(() => {
        window.Joomla = {Text: {_: key => key}};
        audio_spectrum_conf.music = {waveColor: '#246', progressColor: '#48a'};
        fcview_mediafile_base_url.music = '/tracks';
        new fc_Waveform_LazyLoad(document.body);
      });
      await page.waitForFunction(() => window.audio_spectrum_arr[0]?.loaded, null, {timeout: 5000});
      await page.locator('#fc_mediafile_audio_spectrum_track_0').locator('canvas').first().waitFor({state: 'visible'});
      assert.equal(await page.evaluate(() => audio_spectrum_arr[0].getDuration()), 2);
      // The start of the file is requested without waiting for Play
      for (let i = 0; i < 50 && !audioRequests; i++) await page.waitForTimeout(50);
      assert(audioRequests > 0, 'the start of the audio file is loaded in advance');
      await page.getByRole('button', {name: 'Play'}).click();
      release();
      if (missing) {
        await page.locator('.fc-mediafile-load-error').waitFor({state: 'visible'});
        assert(await page.getByRole('button', {name: 'Play'}).isEnabled());
      } else {
        await page.waitForFunction(() => audio_spectrum_arr[0].getCurrentTime() > 0);
        assert.equal(await page.locator('.fc-mediafile-load-error').count(), 0);
      }
      assert.deepEqual(errors, []);
      await page.close();
    }
    console.log('Passed playback with precomputed peaks, missing peaks, direct decoding, drawing before the audio file and a missing file');
  } finally {
    await browser.close();
  }
}

test().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
