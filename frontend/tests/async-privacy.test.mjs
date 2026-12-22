import test from 'node:test';
import assert from 'node:assert/strict';
import { Window } from 'happy-dom';
import { WorkspaceOperations } from '../src/workspace-operations.js';

function setup() {
  const browser = new Window({ url: 'http://127.0.0.1:8000/workspace' });
  browser.document.cookie = 'XSRF-TOKEN=fictional-test; path=/';
  browser.document.body.innerHTML = '<main id="main"></main><dialog id="record-dialog"></dialog>';
  for (const key of ['window', 'document', 'location', 'Element', 'HTMLElement', 'HTMLInputElement', 'HTMLSelectElement', 'HTMLFormElement', 'HTMLDialogElement', 'FormData']) globalThis[key] = key === 'window' ? browser : browser[key];
  let user = { id: 1, permissions: ['reports.read', 'donors.read'] };
  const notices = [];
  const context = { user: () => user, dialog: browser.document.querySelector('dialog'), toast: value => notices.push(value), remember: () => {}, refresh: async () => {}, navigate: () => {}, expired: () => { user = null; } };
  return { browser, context, notices, operations: new WorkspaceOperations(context), signOut: () => { user = null; } };
}
const response = body => new Response(JSON.stringify(body), { status: 200 });

test('late clinical-history response cannot reopen private content after sign-out', async () => {
  const { browser, operations, context, signOut } = setup();
  let resolve;
  globalThis.fetch = () => new Promise(done => { resolve = done; });
  operations.state = { id: 'donor-id', category: 'screening', data: { data: [{ id: 'entry-id' }] } };
  const trigger = browser.document.createElement('button');
  trigger.dataset.op = 'clinical-history'; trigger.dataset.id = 'entry-id';
  const pending = operations.command(trigger);
  operations.clear(); signOut();
  resolve(response({ data: [{ version: 1, snapshot: { source_reference: 'PRIVATE-FICTIONAL-SOURCE', payload: { notes: 'Restricted fictional note' } } }], meta: { total: 1, current_page: 1, last_page: 1 } }));
  await pending;
  assert.equal(context.dialog.open, false);
  assert.equal(context.dialog.innerHTML, '');
  await browser.close();
});

test('a late alert response cannot refresh another page or announce a stale save', async () => {
  const { browser, operations, context, notices } = setup();
  let finish;
  globalThis.fetch = () => new Promise(resolve => { finish = resolve; });
  let refreshes = 0;
  context.refresh = async () => { refreshes++; };
  operations.state = { section: 'alerts' };
  const trigger = browser.document.createElement('button');
  trigger.dataset.op = 'reconcile';
  const pending = operations.command(trigger);
  operations.clear();
  finish(response({}));
  await pending;
  assert.equal(refreshes, 0);
  assert.equal(notices.length, 0);
  await browser.close();
});

test('a late clinical page cannot replace another open dialog', async () => {
  const { browser, operations, context } = setup();
  let finish;
  globalThis.fetch = () => new Promise(resolve => { finish = resolve; });
  operations.state = { id: 'qa', category: 'screening', data: { data: [{ id: 'entry' }] } };
  const trigger = browser.document.createElement('button');
  trigger.dataset.op = 'clinical-history';
  trigger.dataset.id = 'entry';
  context.dialog.append(trigger);
  context.dialog.showModal();
  const pending = operations.command(trigger);
  context.dialog.close();
  context.dialog.textContent = 'Another form';
  context.dialog.showModal();
  finish(response({ data: [], meta: { total: 0, current_page: 1, last_page: 1 } }));
  await pending;
  assert.equal(context.dialog.textContent, 'Another form');
  await browser.close();
});

test('late report export cannot download after navigating away', async () => {
  const { browser, operations, notices } = setup();
  let resolve; let downloads = 0;
  globalThis.fetch = () => new Promise(done => { resolve = done; });
  const original = URL.createObjectURL; URL.createObjectURL = () => { downloads += 1; return 'blob:fictional'; };
  try {
    operations.state = { kind: 'inventory', params: new URLSearchParams(), data: { data: [] } };
    const trigger = browser.document.createElement('button'); trigger.dataset.op = 'report-export';
    const pending = operations.command(trigger);
    operations.clear();
    resolve(response({ csv: 'Private fictional report', filename: 'inventory.csv', row_count: 1 }));
    await pending;
    assert.equal(downloads, 0); assert.equal(notices.length, 0);
  } finally { URL.createObjectURL = original; await browser.close(); }
});

test('editing filters during CSV preparation prevents a stale download', async () => {
  const { browser, operations, notices } = setup();
  const main = browser.document.querySelector('main');
  main.innerHTML = '<button data-op="report-export">Download</button><form data-filter-form="reports"><input name="location" value="QA"><span role="status"></span></form>';
  operations.state = { kind: 'inventory', params: new URLSearchParams('location=QA'), data: { data: [] } };
  const button = main.querySelector('button');
  let finish;
  globalThis.fetch = () => new Promise(resolve => { finish = resolve; });
  const original = URL.createObjectURL;
  URL.createObjectURL = () => assert.fail('The previous filter selection must not be downloaded');
  try {
    const pending = operations.command(button);
    assert.match(main.textContent, /Preparing CSV/);
    main.querySelector('input').value = 'Other';
    finish(response({ csv: 'units\n4', filename: 'inventory-report.csv', row_count: 1 }));
    await pending;
    assert.match(notices.at(-1), /Filters changed/);
    assert.equal(button.disabled, true);
    assert.equal(button.hasAttribute('aria-busy'), false);
    main.querySelector('input').value = 'QA';
    assert.equal(operations.syncExport(), true);
    assert.equal(button.disabled, false);
  } finally { URL.createObjectURL = original; await browser.close(); }
});

test('incomplete reports and unconfirmed alert actions never announce success', async () => {
  const { browser, operations, notices } = setup();
  const trigger = browser.document.createElement('button');
  try {
    operations.state = { kind: 'inventory', params: new URLSearchParams(), data: { data: [] } };
    globalThis.fetch = async () => response({});
    trigger.dataset.op = 'report-export';
    await assert.rejects(operations.command(trigger), /No file was downloaded/);
    assert.equal(trigger.disabled, false);
    trigger.dataset.op = 'reconcile';
    await assert.rejects(operations.command(trigger), /not confirmed/);
    assert.equal(trigger.disabled, false);
    assert.deepEqual(notices, []);
  } finally { await browser.close(); }
});

test('report navigation rejects unsupported kinds before requesting data', async () => {
  const { browser, operations } = setup();
  let requests = 0; globalThis.fetch = async () => { requests += 1; return response({ data: [] }); };
  await assert.rejects(operations.render('reports', '', new URLSearchParams('kind=donations')), error => error.status === 404);
  assert.equal(requests, 0);
  await browser.close();
});

test('public counts still expire while a refresh response is pending', async () => {
  const { browser } = setup();
  let calls = 0; let resolve; let expire;
  const nativeTimeout = globalThis.setTimeout; const nativeClear = globalThis.clearTimeout; const expiryToken = {};
  globalThis.setTimeout = (callback, delay, ...args) => delay > 60000 ? (expire = callback, expiryToken) : nativeTimeout(callback, delay, ...args);
  globalThis.clearTimeout = token => { if (token === expiryToken) expire = null; else nativeClear(token); };
  const now = Date.now();
  globalThis.fetch = async () => {
    if (++calls <= 2 || calls === 4) return response({ state: 'available', facility_contact: {label: 'QA', phone: '+12025550100'}, data: [{ blood_type: 'O+', component: 'QA component', location: 'QA center', units: 77 }], published_at: new Date(now).toISOString(), valid_until: new Date(now + 3600000).toISOString() });
    return new Promise(done => { resolve = done; });
  };
  const waitFor = async predicate => { for (let i = 0; i < 100; i++) { if (predicate()) return; await new Promise(done => setTimeout(done, 5)); } assert.ok(predicate()); };
  try {
    browser.document.querySelector('#main').innerHTML = '<div id="publication"></div>';
    await import('../src/availability.js');
    await waitFor(() => browser.document.querySelector('.availability-grid'));
    browser.dispatchEvent(new browser.Event('pageshow'));
    assert.equal(calls, 1, 'initial pageshow must not restart the completed first request');
    const bank = browser.document.querySelector('#bank-filter');
    bank.focus();
    bank.value = 'QA center';
    bank.dispatchEvent(new browser.Event('change', { bubbles: true }));
    assert.equal(browser.document.activeElement, browser.document.querySelector('#bank-filter'));
    assert.equal(browser.document.querySelector('#bank-filter').value, 'QA center');
    assert.equal(browser.document.querySelector('.facility-contact'), null);
    const all = browser.document.querySelector('#bank-filter');
    all.value = '';
    all.dispatchEvent(new browser.Event('change', { bubbles: true }));
    const contact = browser.document.querySelector('.facility-contact a');
    contact.focus();
    browser.document.querySelector('#refresh-availability').click();
    await waitFor(() => calls === 2 && !browser.document.querySelector('#publication').hasAttribute('aria-busy'));
    assert.equal(browser.document.querySelector('#bank-filter').value, '');
    assert.equal(browser.document.activeElement, contact, 'an unchanged refresh preserves the focused link');
    assert.match(browser.document.querySelector('#publication').textContent, /Checked.*PHT/);
    assert.doesNotMatch(browser.document.querySelector('#publication').textContent, /Valid until|Last published/);
    browser.document.querySelector('#refresh-availability').click();
    await waitFor(() => resolve);
    assert.equal(typeof expire, 'function', 'refresh must retain the existing expiry timer');
    expire();
    assert.equal(browser.document.querySelector('.facility-contact'), null);
    assert.equal(browser.document.activeElement, browser.document.querySelector('#refresh-availability'));
    assert.equal(browser.document.querySelector('.availability-grid'), null);
    assert.match(browser.document.querySelector('#main').textContent, /needs an update/);
    resolve(response({ state: 'unavailable', data: [] }));
    await waitFor(() => browser.document.querySelector('#main').textContent.includes('not published'));
    browser.document.querySelector('#refresh-availability').click();
    await waitFor(() => browser.document.querySelector('.availability-grid'));
    Object.defineProperty(browser.document, 'hidden', { configurable: true, value: true });
    browser.document.dispatchEvent(new browser.Event('visibilitychange'));
    assert.equal(browser.document.querySelector('.availability-grid'), null);
    assert.equal(browser.document.querySelector('.facility-contact'), null);
    assert.equal(expire, null);
    Object.defineProperty(browser.document, 'hidden', { configurable: true, value: false });
    browser.document.dispatchEvent(new browser.Event('visibilitychange'));
    await waitFor(() => calls === 5);
    assert.match(browser.document.querySelector('#publication').textContent, /Checking published/);
    resolve(response({ state: 'unavailable', data: [] }));
    await waitFor(() => browser.document.querySelector('#main').textContent.includes('not published'));
  } finally { browser.dispatchEvent(new browser.Event('pagehide')); await browser.close(); globalThis.setTimeout = nativeTimeout; globalThis.clearTimeout = nativeClear; }
});
