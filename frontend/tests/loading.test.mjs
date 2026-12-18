import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { Window } from 'happy-dom';
import { WorkspaceOperations } from '../src/workspace-operations.js';
import { loginView } from '../src/workspace-ui.js';

function setup() {
  const browser = new Window({ url: 'http://127.0.0.1:8000/workspace' });
  for (const key of ['window', 'document', 'location', 'Element', 'HTMLElement', 'HTMLInputElement', 'HTMLSelectElement', 'HTMLFormElement', 'HTMLDialogElement', 'FormData']) globalThis[key] = key === 'window' ? browser : browser[key];
  Object.defineProperty(globalThis, 'navigator', { value: browser.navigator, configurable: true });
  return browser;
}
const reply = data => new Response(JSON.stringify(data));

test('stock banner reads only the recipient count, preserves focus and clears stale alerts', async () => {
  const browser = setup();
  const user = { id: 7, permissions: ['inventory.read'] };
  const region = document.createElement('div');
  region.id = 'stock-alert-notice';
  document.body.append(region);
  const operations = new WorkspaceOperations({ user: () => user });
  const calls = [];
  let count = 1;
  globalThis.fetch = async path => {
    calls.push(path);
    return reply({ unacknowledged_open_count: count });
  };
  const refresh = async () => {
    operations.stopAlerts();
    operations.watchAlerts();
    operations.watchAlerts();
    await new Promise(resolve => setImmediate(resolve));
  };
  try {
    await refresh();
    assert.deepEqual(calls, ['/api/v1/stock-alerts?summary=1']);
    const link = region.querySelector('a');
    link.focus();
    count = 2;
    await refresh();
    assert.equal(document.activeElement, link);
    assert.match(link.textContent, /2 stock alerts/);
    count = null;
    await refresh();
    assert.match(region.textContent, /could not be refreshed/);
    count = 0;
    await refresh();
    assert.equal(region.hidden, true);
    user.permissions = [];
    await refresh();
    assert.equal(calls.length, 4);
    assert.equal(region.textContent, '');
  } finally { operations.stopAlerts(); await browser.close(); }
});

test('authenticated workspace renders its initial page without a CSRF round trip', async () => {
  const browser = setup(); const calls = [];
  browser.document.write((await readFile(new URL('../connected.html', import.meta.url), 'utf8')).replace(/<script[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, ''));
  globalThis.fetch = async path => {
    calls.push(path);
    if (path === '/api/v1/me') return reply({ data: { id: 1, name: 'Fictional reader', permissions: ['donors.read'] } });
    if (path.startsWith('/api/v1/donors?')) return reply({ data: [], meta: { total: 0, current_page: 1, last_page: 1 } });
    throw new Error('Unexpected startup request: ' + path);
  };
  try {
    await import('../src/workspace.js');
    assert.equal(calls.length, 2);
    const picker = browser.document.querySelector('#workspace-section');
    assert.equal(picker.value, 'overview');
    assert.ok(picker.querySelector('option[value="donors"]'));
    assert.equal(picker.querySelector('option[value="staff"]'), null);
    assert.match(browser.document.querySelector('main').textContent, /Workspace overview/);
    const scrolled = new Promise(resolve => { browser.scrollTo = resolve; });
    picker.value = 'donors';
    picker.dispatchEvent(new browser.Event('change'));
    const scroll = await scrolled;
    assert.equal(browser.document.activeElement, browser.document.querySelector('main'));
    assert.equal(scroll?.top, 0);
    assert.equal(browser.document.querySelector('main').hasAttribute('aria-busy'), false);
  } finally { browser.dispatchEvent(new browser.Event('pagehide')); await browser.close(); }
});

test('workspace clears private state across tabs, late refreshes and history restores', async () => {
  const browser = setup();
  const { document } = browser;
  document.write((await readFile(new URL('../connected.html', import.meta.url), 'utf8')).replace(/<script[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, ''));
  let channel;
  class TestChannel {
    constructor() { channel = this; }
    close() { this.closed = true; }
  }
  Object.defineProperty(browser, 'BroadcastChannel', { value: TestChannel });
  const account = { id: 42, name: 'Private QA account', email: 'qa@example.test', permissions: [] };
  let resolveRefresh;
  let reads = 0;
  globalThis.fetch = async path => {
    assert.equal(path, '/api/v1/me');
    reads++;
    if (reads === 2) return new Promise(resolve => { resolveRefresh = resolve; });
    if (reads === 4) return new Response('{}', { status: 401 });
    return reply({ data: account });
  };
  const restore = async () => {
    const event = new browser.Event('pageshow');
    Object.defineProperty(event, 'persisted', { value: true });
    browser.dispatchEvent(event);
    await new Promise(resolve => setImmediate(resolve));
  };
  try {
    await import('../src/workspace.js?session-lifecycle');
    document.querySelector('.skip-link').click();
    assert.equal(document.activeElement, document.querySelector('#main'));
    assert.equal(browser.location.hash, '');
    document.querySelector('[data-command="account"]').click();
    document.querySelector('#record-dialog [data-command="refresh-session"]').click();
    assert.equal(typeof resolveRefresh, 'function');
    channel.onmessage({ data: 'signed-out' });
    resolveRefresh(reply({ data: account }));
    await new Promise(resolve => setTimeout(resolve, 20));
    assert.ok(document.querySelector('#server-login'));
    assert.equal(document.querySelector('#record-dialog').innerHTML, '');
    assert.ok(!document.body.textContent.includes(account.name));
    browser.dispatchEvent(new browser.Event('pagehide'));
    assert.ok(channel.closed);
    assert.equal(document.querySelector('#main').textContent, '');
    browser.location.hash = '#/overview';
    await restore();
    assert.equal(reads, 3);
    assert.equal(document.querySelector('#account-label').textContent, account.name);
    document.querySelector('[data-command="account"]').click();
    browser.dispatchEvent(new browser.Event('pagehide'));
    assert.ok(!document.body.textContent.includes(account.email));
    assert.ok(!document.body.textContent.includes(account.name));
    await restore();
    assert.equal(reads, 4);
    assert.ok(document.querySelector('#server-login'));
  } finally { await browser.close(); }
});

test('returning to a visible workspace rechecks the session and clears expired dialogs', async () => {
  const browser = setup();
  const { document } = browser;
  document.write((await readFile(new URL('../connected.html', import.meta.url), 'utf8')).replace(/<script[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, ''));
  let calls = 0;
  globalThis.fetch = async path => {
    assert.equal(path, '/api/v1/me');
    if (++calls === 1) return reply({ data: { id: 2, name: 'QA reader', permissions: [] } });
    return new Response('{}', { status: 401 });
  };
  try {
    await import('../src/workspace.js?visible-session');
    document.querySelector('[data-command="account"]').click();
    Object.defineProperty(document, 'hidden', { value: true, configurable: true });
    document.dispatchEvent(new browser.Event('visibilitychange'));
    assert.equal(calls, 1);
    Object.defineProperty(document, 'hidden', { value: false, configurable: true });
    document.dispatchEvent(new browser.Event('visibilitychange'));
    document.dispatchEvent(new browser.Event('visibilitychange'));
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calls, 2);
    assert.ok(document.querySelector('#server-login'));
    assert.equal(document.querySelector('#record-dialog').innerHTML, '');
    assert.ok(!document.body.textContent.includes('QA reader'));
  } finally { browser.dispatchEvent(new browser.Event('pagehide')); await browser.close(); }
});

test('donation and source-link pages start their independent reads together', async () => {
  for (const section of ['donations', 'trace']) {
    const browser = setup(); const pending = [];
    browser.document.body.innerHTML = '<dialog></dialog>';
    const operations = new WorkspaceOperations({ user: () => ({ id: 1, permissions: ['donors.read', 'inventory.read'] }), dialog: browser.document.querySelector('dialog') });
    globalThis.fetch = path => new Promise(resolve => { pending.push({ path, resolve }); });
    try {
      const result = operations.render(section, 'fictional-donor', new URLSearchParams());
      assert.equal(pending.length, 2, 'history must start before the donor response arrives');
      assert.equal(pending[0].path, '/api/v1/donors/fictional-donor');
      assert.match(pending[1].path, section === 'trace' ? /\/units\?/ : /\/donations\?/);
      pending[0].resolve(reply({ data: { id: 'fictional-donor', name: 'Fictional donor', can_update: false } }));
      pending[1].resolve(reply({ data: [], completed_count: 0, meta: { total: 0, current_page: 1, last_page: 1 } }));
      assert.match(await result, /Fictional donor/);
    } finally { operations.stopAlerts(); await browser.close(); }
  }
});

test('sign-in keeps the form beside its introduction and recovery help inside the form', async () => {
  const browser = setup();
  try {
    browser.document.body.innerHTML = loginView();
    const layout = browser.document.querySelector('.login-layout');
    assert.equal(layout.children.length, 2);
    assert.equal(layout.children[1].id, 'server-login');
    assert.ok(layout.querySelector('#server-login a[href="/recovery"]'));
  } finally { await browser.close(); }
});
