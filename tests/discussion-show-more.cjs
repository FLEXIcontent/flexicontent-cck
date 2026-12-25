'use strict';
// The 'show more' button of the comments: threads that were written or trashed meanwhile must not repeat or skip others.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');

(async () => {
  const browser = await chromium.launch();
  try {
    // The comments of the server, in the order of the page
    let server;
    const li = id => `<li class="fcdc-thread" data-id="${id}"><article class="fcdc-comment" id="fcdc-c-${id}" data-id="${id}">
      <button type="button" class="fcdc-trash" data-action="trash">x</button></article><ol class="fcdc-replies"></ol></li>`;
    const open = async (count, sort = 'newest') => {
      server = Array.from({length: count}, (_, i) => count - i);
      const page = await browser.newPage();
      page.on('dialog', dialog => dialog.accept());
      page.on('pageerror', error => { throw error; });
      page.requests = 0;
      await page.route('http://fc.test/**', route => {
        const request = route.request();
        const url = new URL(request.url());
        if (!url.search) {
          const config = JSON.stringify({field: 7, item: 1, key: '7_1', token: 'a', page: 3}).replace(/"/g, '&quot;');
          return route.fulfill({contentType: 'text/html', body: `<div data-fcdc="${config}"><div class="fcdc-box">
            <select class="fcdc-sort-select"><option value="${sort}" selected></option></select>
            <form class="fcdc-form"><input type="hidden" name="parent_id" value="0"><textarea name="text"></textarea><button type="submit">Send</button><div class="fcdc-form-msg" hidden></div></form>
            <ol class="fcdc-list">${server.slice(0, 3).map(li).join('')}</ol><p class="fcdc-empty" hidden></p>
            <button type="button" class="fcdc-more" data-offset="3" data-more="1">More</button></div></div>`});
        }
        page.requests++;
        const data = request.method() === 'POST' ? new URLSearchParams(request.postData()) : url.searchParams;
        let answer;
        if (data.get('extfunc') === 'dcPost') {
          const id = Math.max(...server) + 1;
          sort === 'oldest' ? server.push(id) : server.unshift(id);
          answer = {html: li(id), id, parent: 0, total: server.length, label: '', message: ''};
        } else if (data.get('extfunc') === 'dcModerate') {
          const id = Number(data.get('comment_id'));
          server = server.filter(other => other !== id);
          answer = {id, ids: [id], total: server.length, label: ''};
        } else {
          const known = (data.get('known') || '').split(',').filter(Boolean).map(Number);
          const first = sort === 'newest' ? Math.max(0, server.findIndex(id => known.includes(id))) : 0;
          const rest = server.slice(first).filter(id => !known.includes(id));
          answer = {html: rest.slice(0, 3).map(li).join(''), offset: known.length + rest.slice(0, 3).length, more: rest.length > 3};
        }
        return route.fulfill({contentType: 'application/json', body: JSON.stringify(answer)});
      });
      await page.goto('http://fc.test/page');
      await page.addScriptTag({path: path.resolve(__dirname, '../plugins/flexicontent_fields/discussion/js/discussion.js')});
      return page;
    };
    const shown = page => page.locator('.fcdc-list > li').evaluateAll(items => items.map(item => Number(item.dataset.id)));
    const settled = page => page.waitForFunction(() => !document.querySelector('button:disabled'));
    const more = async page => { await page.locator('.fcdc-more').click(); await settled(page); };
    const trash = async (page, id) => { await page.locator(`#fcdc-c-${id} .fcdc-trash`).click(); await page.waitForSelector(`#fcdc-c-${id}`, {state: 'detached'}); };
    const write = async page => {
      const before = (await shown(page)).length;
      await page.locator('.fcdc-form textarea').fill('Hello');
      await page.locator('.fcdc-form [type="submit"]').click();
      await page.waitForFunction(n => document.querySelectorAll('.fcdc-list > li').length > n, before);
      await settled(page);
    };
    const all = async page => { for (let i = 0; i < 20 && await page.locator('.fcdc-more').isVisible(); i++) await more(page); return shown(page); };

    {
      let page = await open(8);
      assert.deepEqual(await all(page), [8, 7, 6, 5, 4, 3, 2, 1], 'nothing changed');

      page = await open(8);
      await trash(page, 7);
      assert.deepEqual(await all(page), [8, 6, 5, 4, 3, 2, 1], 'a trashed thread: the next one is not skipped');

      page = await open(8);
      await write(page);
      assert.deepEqual(await all(page), [9, 8, 7, 6, 5, 4, 3, 2, 1], 'a new comment: no thread is repeated');

      page = await open(8);
      await write(page);
      await trash(page, 9);
      assert.deepEqual(await all(page), [8, 7, 6, 5, 4, 3, 2, 1], 'a new comment that is trashed: nothing is skipped');

      page = await open(8);
      await write(page);
      await more(page);
      await trash(page, 9);
      assert.deepEqual(await all(page), [8, 7, 6, 5, 4, 3, 2, 1], 'the same after more threads were loaded');

      page = await open(8);
      server = [11, 10, 9].concat(server);
      await more(page);
      assert.deepEqual(await shown(page), [8, 7, 6, 5, 4, 3], 'comments of others do not move the next ones');
      assert.equal(page.requests, 1);

      page = await open(8);
      server = server.filter(id => id !== 7);
      assert.deepEqual(await all(page), [8, 7, 6, 5, 4, 3, 2, 1], 'another moderator trashed a thread: the next one is not skipped');

      page = await open(8);
      server = server.filter(id => id < 6);
      assert.deepEqual(await all(page), [8, 7, 6, 5, 4, 3, 2, 1], 'all threads of the page were trashed by another moderator');

      page = await open(8, 'oldest');
      server.reverse();
      await page.locator('.fcdc-list').evaluate((list, html) => { list.innerHTML = html; }, server.slice(0, 3).map(li).join(''));
      await write(page);
      assert.deepEqual(await all(page), [9, 1, 2, 3, 4, 5, 6, 7, 8], 'the oldest first: the new comment is not repeated at the end');
    }
    console.log('discussion-show-more: passed');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
