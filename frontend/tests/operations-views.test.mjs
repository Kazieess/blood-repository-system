import test from 'node:test';
import assert from 'node:assert/strict';
import * as view from '../src/operations-views.js';
import { toInstant } from '../src/workspace-operations.js';

test('clinical values and historical definitions escape private entered content', () => {
  const html = view.clinicalValues({ notes: '<script>private()</script>', results: { qa: '<img onerror=alert(1)>' }, definitions: [{ key: 'qa', label: '<unsafe>', reference_text: '<reference>', unit: '<unit>' }] });
  assert.ok(!html.includes('<script>')); assert.ok(!html.includes('<img')); assert.ok(html.includes('&lt;unsafe&gt;')); assert.ok(html.includes('&lt;reference&gt;'));
});
test('Philippine input timestamps round-trip and invalid values remain safe', () => {
  assert.equal(toInstant('2026-11-09T08:30'), '2026-11-09T00:30:00.000Z');
  assert.equal(view.phtInput('2026-11-09T00:30:00Z'), '2026-11-09T08:30');
  const time = view.phtInput('2026-11-09T16:30:45Z', true);
  assert.equal(time, '2026-11-10T00:30:45');
  assert.equal(toInstant(time), '2026-11-09T16:30:45.000Z');
  assert.equal(view.phtInput('invalid'), '');
});
test('operations lists have semantic mobile cards as well as desktop records', () => {
  const html = view.records(['Reference', 'State'], [['QA-001', 'Spoiled']], 'Fictional units');
  assert.ok(html.includes('<table>')); assert.ok(html.includes('ops-cards')); assert.ok(html.includes('<dt>State</dt>')); assert.ok(html.includes('Spoiled'));
});

test('inventory separates global stock shares from filtered records and flags expiry', () => {
  const data = {
    data: [{ id: '1', reference: 'QA-1', status: 'quarantined', expired: true, expires_at: '2026-11-09T00:00:00Z' }],
    available_total: 3, available_by_type: { 'O+': 2, 'A-': 1 },
    meta: { current_page: 1, last_page: 1, total: 1 },
  };
  const render = () => view.inventory({ data, params: new URLSearchParams('status=expired') }, false);
  const html = render();
  assert.match(html, /href="#\/inventory\?status=available&amp;blood_type=O%2B" aria-label="O\+, 2 available units"/);
  assert.match(html, /max="3" value="2"/);
  assert.match(html, /badge danger">Expired/);
  assert.match(html, /Open unit QA-1/);
  assert.match(html, /Clear filters/);
  data.available_total = 0;
  data.available_by_type = {};
  assert.equal(render().match(/max="1" value="0"/g).length, 8);
});

test('inventory, unit and trace views never present expired or unverified stock as available', () => {
  for (const state of ['expired', 'unverified']) {
    const item = { id: '1', status: 'available', stock_state: state, expired: state === 'expired', history: [] };
    const data = { data: [item], available_total: 0, meta: { current_page: 1, last_page: 1, total: 1 } };
    const page = { donor: { name: 'QA' }, data, params: new URLSearchParams() };
    for (const html of [view.inventory(page, false), view.trace(page), view.unit({ data: { data: item } }, false)]) {
      assert.match(html, new RegExp('class="badge danger">' + view.titleCase(state) + '<'));
      assert.doesNotMatch(html, /class="badge [^"]*">Available</);
    }
  }
});

test('released stock keeps its historical expiry date without a current expired-stock warning', () => {
  const item = { status: 'released', expired: true, allowed_actions: [], expires_at: '2026-11-09T00:00:00Z', history: [] };
  const detail = view.unit({ data: { data: item } }, true);
  assert.match(detail, /Released/);
  assert.doesNotMatch(detail, /unit is expired|unit-action/);
});

test('unsupported backup adapters do not offer snapshot or restore controls', () => {
  const html = view.backups({ params: new URLSearchParams(), data: {
    supported: false, data: [{ id: 'test', status: 'completed', bytes: 1024 }],
    meta: { total: 1, current_page: 1, last_page: 1 },
  } });
  assert.doesNotMatch(html, /data-op="backup-(new|restore)"/);
  assert.match(html, /Restore unavailable/);
});

test('inventory keeps filters reachable and expands them when the URL filters the list', () => {
  const data = { data: [], available_total: 2, meta: { current_page: 1, last_page: 1, total: 0 } };
  const render = query => view.inventory({ data, params: new URLSearchParams(query) }, true);
  assert.match(render('page=2'), /<details class="inventory-filters"><summary>Filter inventory/);
  assert.match(render('status=pending&location=QA'), /<details class="inventory-filters" open><summary>Filter inventory \(2 active\)/);
  assert.match(render('status=pending'), /value="pending" selected/);
});
