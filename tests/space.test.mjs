import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const script = fs.readFileSync(new URL('../public_html/assets/space.js', import.meta.url), 'utf8');
const ORIGIN = 'https://life.example';
const SHARED = ['/state.php', '/kanban.php', '/attachments.php', '/finance-obligations.php', '/habittify/api.php'];

class FixtureURL extends URL {
  static createObjectURL() { return 'blob:fixture'; }
  static revokeObjectURL() {}
}

/** A browser tab with its own sessionStorage, fetch, XMLHttpRequest and document. */
function tab(stored = null) {
  const calls = { fetch: [], reloads: 0, headers: [], downloads: [] };
  const storage = new Map(stored === null ? [] : [['lifeos_space', stored]]);
  const listeners = [];
  class XMLHttpRequest {
    open(method, url) { this.url = url; }
    setRequestHeader(name, value) { calls.headers.push([name, value]); }
    send() { calls.sent = true; }
  }
  const document = {
    documentElement: { dataset: {} },
    addEventListener: (type, listener, options) => listeners.push({ type, listener, options }),
    createElement: () => ({ click() { calls.downloads.push(this); }, remove() {} }),
    body: { append() {} },
  };
  const window = {
    location: { href: ORIGIN + '/', origin: ORIGIN, reload: () => { calls.reloads++; } },
    sessionStorage: { getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, String(value)) },
    fetch: async (input, init) => { calls.fetch.push({ input, init }); return { ok: true, blob: async () => 'blob' }; },
    XMLHttpRequest, document, URL: FixtureURL, Headers, Request, Promise, setTimeout: () => 0,
  };
  window.window = window;
  window.top = window;
  vm.runInNewContext(script, window);
  return { window, calls, storage, listeners };
}
const header = (call, name) => new Headers(call.init?.headers ?? call.input?.headers).get(name);

test('a tab starts in its own space and adds no header', async () => {
  const { window, calls } = tab();
  assert.equal(window.lifeOsSpace.current(), 'mine');
  assert.equal(window.document.documentElement.dataset.space, 'mine');
  await window.fetch('/state.php');
  assert.equal(header(calls.fetch[0], 'X-Space'), null);
});

test('ignores a stored value that is not a known space', () => {
  assert.equal(tab('household').window.lifeOsSpace.current(), 'mine');
  assert.equal(tab('OURS').window.lifeOsSpace.current(), 'mine');
});

test('in Ours, fetch to each shared path carries X-Space: ours', async () => {
  const { window, calls } = tab('ours');
  assert.equal(window.lifeOsSpace.current(), 'ours');
  assert.equal(window.document.documentElement.dataset.space, 'ours');
  for (const path of SHARED) await window.fetch(path + '?x=1', { headers: { Accept: 'application/json' } });
  assert.equal(calls.fetch.length, SHARED.length);
  for (const call of calls.fetch) {
    assert.equal(header(call, 'X-Space'), 'ours');
    assert.equal(header(call, 'Accept'), 'application/json', 'other headers are kept');
  }
});

test('in Ours, secrets, other origins and unknown paths never carry the header', async () => {
  const { window, calls } = tab('ours');
  for (const target of ['/mail.php?view=settings', '/credentials.php', '/users.php', '/household.php', '/logout.php',
    'https://evil.example/state.php', '//evil.example/state.php', '/state.php.bak', '/api/v1/dashboard']) await window.fetch(target);
  assert.equal(calls.fetch.length, 9);
  for (const call of calls.fetch) assert.equal(header(call, 'X-Space'), null, String(call.input));
});

test('in Ours, a Request object keeps its own headers and gains the space', async () => {
  const { window, calls } = tab('ours');
  await window.fetch(new Request(ORIGIN + '/state.php', { method: 'PUT', headers: { 'X-CSRF-Token': 'fixture' } }));
  assert.equal(header(calls.fetch[0], 'X-Space'), 'ours');
  assert.equal(header(calls.fetch[0], 'X-CSRF-Token'), 'fixture');
});

test('in Ours, uploads by XMLHttpRequest carry the header too', () => {
  const { window, calls } = tab('ours');
  const upload = new window.XMLHttpRequest();
  upload.open('POST', '/attachments.php');
  upload.send({});
  assert.deepEqual(calls.headers, [['X-Space', 'ours']]);
  assert.equal(calls.sent, true);
  const other = new window.XMLHttpRequest();
  other.open('GET', '/mail.php');
  other.send();
  assert.equal(calls.headers.length, 1, 'a secret route gets no header');
});

test('in Ours, a download link is fetched with the header and saved as a file', async () => {
  const { calls, listeners } = tab('ours');
  const click = listeners.find(item => item.type === 'click');
  assert.ok(click, 'a click handler is installed');
  let prevented = false;
  const link = { href: ORIGIN + '/attachments.php?id=file%201', getAttribute: name => (name === 'download' ? 'plan.txt' : null), hasAttribute: name => name === 'download' };
  await click.listener({ target: { closest: () => link }, preventDefault: () => { prevented = true; }, defaultPrevented: false, button: 0, ctrlKey: false, metaKey: false, shiftKey: false });
  assert.equal(prevented, true);
  assert.equal(header(calls.fetch[0], 'X-Space'), 'ours');
  assert.equal(calls.downloads.length, 1);
  assert.equal(calls.downloads[0].download, 'plan.txt');
});

test('a link to a secret route is never intercepted in Ours', async () => {
  const { calls, listeners } = tab('ours');
  const click = listeners.find(item => item.type === 'click');
  let prevented = false;
  const link = { href: ORIGIN + '/mail.php', getAttribute: () => 'x.txt', hasAttribute: () => true };
  await click.listener({ target: { closest: () => link }, preventDefault: () => { prevented = true; }, defaultPrevented: false, button: 0, ctrlKey: false, metaKey: false, shiftKey: false });
  assert.equal(prevented, false);
  assert.equal(calls.fetch.length, 0);
});

test('in your own space no click handler is installed', () => {
  assert.equal(tab().listeners.some(item => item.type === 'click'), false);
});

test('switching stores the space for this tab only and reloads', () => {
  const { window, calls, storage } = tab();
  window.lifeOsSpace.set('ours');
  assert.equal(storage.get('lifeos_space'), 'ours');
  assert.equal(calls.reloads, 1);
  const inOurs = tab('ours');
  inOurs.window.lifeOsSpace.set('mine');
  assert.equal(inOurs.storage.get('lifeos_space'), 'mine');
  assert.equal(inOurs.calls.reloads, 1);
});

test('switching to the space you are already in, or to an unknown one, does nothing', () => {
  const { window, calls, storage } = tab();
  window.lifeOsSpace.set('mine');
  window.lifeOsSpace.set('household');
  window.lifeOsSpace.set('');
  assert.equal(calls.reloads, 0);
  assert.equal(storage.has('lifeos_space'), false);
});

test('reset returns a tab in Ours to your own space', () => {
  const { window, calls, storage } = tab('ours');
  window.lifeOsSpace.reset();
  assert.equal(storage.get('lifeos_space'), 'mine');
  assert.equal(calls.reloads, 1);
  const alone = tab();
  alone.window.lifeOsSpace.reset();
  assert.equal(alone.calls.reloads, 0, 'nothing to reset in your own space');
});
