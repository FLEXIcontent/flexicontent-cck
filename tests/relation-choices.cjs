const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const window = { fc_use_choicesjs: true };
const selects = new Map();
const requests = [];
const document = {
  baseURI: 'https://example.invalid/administrator/',
  addEventListener() {},
  getElementById: id => selects.get(id),
};
function row(id) {
  const select = new EventTarget();
  const category = { value: '3', closest: () => box };
  const filter = { name: 'colour', value: 'green', matches: () => false };
  const box = {
    dataset: { field_id: '8', item_id: '5' },
    closest: () => ({ querySelectorAll: () => [filter] }),
    querySelector: selector => selector.includes('cat_selector') ? category : select,
  };
  Object.assign(select, { closest: () => box, multiple: true, isConnected: true, hasAttribute: () => true });
  selects.set(id, select);
  return { select, category, filter };
}
const source = fs.readFileSync(path.join(__dirname, '../plugins/flexicontent_fields/relation/js/form.js'), 'utf8');
vm.runInNewContext(source, {
  window, document, URL, URLSearchParams, AbortController, Event,
  fetch: (url, { signal, body }) => new Promise((resolve, reject) => {
    requests.push({ signal, body, reject, finish: data => resolve({ ok: true, json: () => data }) });
  }),
});

(async () => {
  const { select, category, filter } = row('first');
  row('second');
  const replies = [];
  const search = (term, id = 'first') => window.fc_fetch_relation_choices(id, term,
    options => replies.push(Array.from(options, option => option.value)));
  const result = { options: [{ item_title: 'Garden', item_id: 7 }, { item_title: 'Other', item_id: 9 }] };

  const a = search(''), b = search('Ga');
  assert.equal(requests.length, 1);
  requests[0].finish(result);
  await Promise.all([a, b]);
  assert.deepEqual(replies, [['7:3']]);
  await search('other');
  await search('not found');
  assert.deepEqual(replies.slice(1), [['9:3'], []]);
  assert.equal(requests.length, 1);

  const second = search('', 'second');
  requests[1].finish(result);
  await second;
  select.dispatchEvent(new Event('hideDropdown'));
  const reopen = search('g');
  filter.value = 'blue';
  const changed = search('garden');
  assert(requests[2].signal.aborted);
  assert.equal(requests[3].body.get('customfilts'), 'colour=blue');
  requests[2].finish(result);
  requests[3].finish(result);
  await Promise.all([reopen, changed]);
  assert.equal(replies.length, 5);

  category.value = '6';
  window.fcfield_relation.cat_selector_change(category);
  const error = search('');
  requests[4].finish({ error: 'temporary' });
  await error;
  const retry = search('');
  requests[5].reject(new Error('offline'));
  await retry;
  const ok = search('');
  requests[6].finish(result);
  await ok;
  assert.deepEqual(replies.slice(-3), [[], [], ['7:6', '9:6']]);

  category.value = '';
  await search('');
  assert.deepEqual(replies.at(-1), []);
  assert.equal(requests.length, 7);
  category.value = '6';
  const removed = search('');
  select.isConnected = false;
  requests[7].finish(result);
  await removed;
  assert.equal(replies.length, 9);
  console.log('Relation choices respect row, category, filters, retries and dropdown lifetime');
})().catch(error => { console.error(error); process.exitCode = 1; });
