import test from 'node:test';
import assert from 'node:assert/strict';
import { reports } from '../src/management-views.js';

const render = (section, rows) => reports({
  section, params: new URLSearchParams('kind=expiry&blood_type=O%2B'),
  data: { data: rows, meta: { current_page: 1, last_page: 2, total: 28 }, scope: 'Test' },
});

test('reports separate all filtered pages from the displayed subtotal', () => {
  const html = reports({ section: 'reports', params: new URLSearchParams('page=2'), data: {
    scope: 'Test', data: [{ units: 4, stock_state: 'released' }],
    meta: { total: 26, filtered_quantity: 102, current_page: 2, last_page: 2, from: 26 },
  } });
  assert.match(html, /102<\/strong> units across all filtered pages/);
  assert.match(html, /This page · 4 units/);
  assert.match(html, /Showing 26–26 of 26/);
});

test('report summaries label page scope, combine states, and preserve filters', () => {
  const html = render('reports', [{ stock_state: 'expired', units: '4' }, { stock_state: 'expired', units: 3 }]);
  assert.match(html, /This page · 7 units/);
  assert.match(html, /expired<\/dt><dd>7/);
  assert.match(html, /value="O\+" selected/);
  assert.match(html, /kind=expiry&amp;blood_type=O%2B&amp;page=2/);
  assert.match(html, /Results pagination/);
  assert.throws(() => render('reports', [{ units: null }]), /Invalid report count/);
});

test('CSV availability uses the server group limit rather than the quantity or page size', () => {
  const report = total => reports({ section: 'reports', params: new URLSearchParams(), data: {
    data: [{ units: 8000, stock_state: 'released' }], scope: 'QA',
    meta: { total, filtered_quantity: 8050, current_page: 1, last_page: 2, export_limit: 25 },
  } });
  assert.match(report(25), /data-op="report-export"/);
  assert.doesNotMatch(report(26), /data-op="report-export"|CSV includes all pages/);
  assert.match(report(26), /26 groups.*25 groups or fewer/);
  assert.doesNotMatch(reports({ section: 'reports', params: new URLSearchParams(),
    data: { data: [], meta: { total: 0, last_page: 1, current_page: 1 }, scope: 'QA' } }), /data-op="report-export"/);
});

test('donation reports distinguish event states and omit unsupported blood type controls', () => {
  const html = render('donation-reports', [{ status: 'voided', units: 1 }, { status: 'completed', units: 3 }]);
  assert.match(html, /4 donation events/);
  assert.match(html, /completed<\/dt><dd>3/);
  assert.doesNotMatch(html, /name="blood_type"/);
  assert.doesNotMatch(render('reports', []), /This page ·/);
});
