import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { Window } from 'happy-dom';

test('public home links to availability and staff sign-in without a role preview', async () => {
  const browser = new Window({ url: 'http://127.0.0.1:8000/' });
  try {
    const html = await readFile(new URL('../index.html', import.meta.url), 'utf8');
    browser.document.write(html.replace(/<link[^>]+>/g, ''));
    assert.ok(browser.document.querySelector('main h1'));
    assert.ok(browser.document.querySelector('main a[href="/availability"]'));
    assert.ok(browser.document.querySelector('a[href="/workspace"]'));
    assert.equal(browser.document.querySelector('form, script, select'), null);
  } finally {
    await browser.close();
  }
});

test('staff forecast route reads saved results and denies users without report access', async () => {
  const browser = new Window({ url: 'http://127.0.0.1:8000/workspace#/forecasts' });
  for (const key of ['window', 'document', 'location', 'HTMLElement', 'Element', 'HTMLInputElement', 'HTMLSelectElement', 'HTMLFormElement', 'HTMLDialogElement', 'FormData']) globalThis[key] = key === 'window' ? browser : browser[key];
  Object.defineProperty(globalThis, 'navigator', { value: browser.navigator, configurable: true });
  browser.document.write((await readFile(new URL('../connected.html', import.meta.url), 'utf8')).replace(/<script[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, ''));
  const { WorkspaceOperations } = await import('../src/workspace-operations.js');
  let user = { permissions: [] };
  const operations = new WorkspaceOperations({ user: () => user, dialog: document.querySelector('dialog') });
  const calls = [];
  globalThis.fetch = async (path, options) => {
    calls.push([path, options.method]);
    return new Response(JSON.stringify({ data: { status: 'insufficient_data' } }));
  };
  try {
    await assert.rejects(operations.render('forecasts', '', new URLSearchParams()), error => error.status === 403);
    assert.deepEqual(calls, []);
    user = { permissions: ['reports.read'] };
    assert.match(await operations.render('forecasts', '', new URLSearchParams()), /More verified history is needed/);
    assert.deepEqual(calls, [['/api/v1/forecasts/releases', 'GET']]);
    assert.match(operations.links(), /href="#\/forecasts"/);
  } finally {
    operations.stopAlerts();
    await browser.close();
  }
});
