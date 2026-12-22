import test from 'node:test';
import assert from 'node:assert/strict';
import { availabilityView, publicationLifetime } from '../src/public-views.js';
import { reports, publications } from '../src/management-views.js';

test('staff history uses the server status even when the device clock differs', () => {
  const row = { published_at: '2020-01-01T00:00:00Z', valid_until: '2020-01-01T01:00:00Z' };
  const data = ['available', 'superseded', 'withdrawn', 'unknown'].map(state => ({ ...row, state, id: state }));
  const html = publications({ data: { data, locations: ['QA'], checked_at: row.published_at } });
  assert.match(html, /Status checked/);
  assert.match(html, /data-id="available"/);
  assert.match(html, /Replaced/);
  assert.match(html, /Withdrawn/);
  assert.doesNotMatch(html, /data-id="(superseded|withdrawn|unknown)"/);
  const empty = publications({ data: { data: [], locations: [] } });
  assert.match(empty, /Register inventory/);
  assert.doesNotMatch(empty, /publication-new/);
});
test('publication expiry follows server time and deducts time in transit', () => {
  const snapshot = { state: 'available', checked_at: '2020-01-01T00:00:00Z', valid_until: '2020-01-01T00:00:01Z', data: [] };
  assert.equal(publicationLifetime(snapshot, 300), 700);
  assert.equal(publicationLifetime(snapshot, 1000), 0);
  assert.equal(publicationLifetime({ ...snapshot, checked_at: 'invalid' }), 0);
  assert.equal(publicationLifetime({ ...snapshot, state: 'unavailable' }), 0);
  assert.match(availabilityView(snapshot), /Refresh availability/);
  assert.doesNotMatch(availabilityView(snapshot), /No units in this publication|Valid until|Last published/);
});

test('bank selection keeps counts separate and hides unrelated contact information', () => {
  const snapshot = { state: 'available', valid_until: new Date(Date.now() + 60000).toISOString(),
    facility_contact: { banks: ['North', 'South', 'East'], label: 'North', phone: '+12025550100' },
    data: [{ location: 'North', units: 3, component: 'A', blood_type: 'A+' }, { location: 'South', units: 1, component: 'B', blood_type: 'O-' }] };
  assert.match(availabilityView(snapshot), /3 bags available/);
  assert.match(availabilityView(snapshot), /0 bags available/);
  const selected = availabilityView(snapshot, 'South');
  assert.match(selected, /1 bag available/);
  assert.doesNotMatch(selected, /tel:|3 bags available|0 bags available/);
});

test('invalid bank data hides the entire publication and keeps refresh available', () => {
  const row = { location: 'North', units: 4, component: 'QA', blood_type: 'O+' };
  const snapshot = { state: 'available', valid_until: new Date(Date.now() + 60000).toISOString(),
    facility_contact: { banks: ['North'], label: 'North', phone: '+12025550100' } };
  for (const data of [null, {}, [row, null], [row, row], [{ ...row, location: 'Other' }],
    [{ ...row, units: '4' }], [{ ...row, units: -1 }], [{ ...row, blood_type: '' }]]) {
    const html = availabilityView({ ...snapshot, data });
    assert.doesNotMatch(html, /bags available|North|tel:|NaN/);
    assert.match(html, /Refresh availability/);
  }
});

test('public availability hides stale counts and escapes approved labels', () => {
  const data = [{ blood_type: 'O+', component: '<script>bad</script>', location: 'QA Center', units: 99 }];
  const result = { state: 'available', data, published_at: new Date().toISOString(), valid_until: new Date(Date.now() + 60000).toISOString() };
  const html = availabilityView(result); assert.ok(html.includes('&lt;script&gt;')); assert.ok(!html.includes('<script>')); assert.ok(html.includes('99'));
  assert.ok(!availabilityView({ ...result, state: 'stale' }).includes('99'));
  assert.ok(!availabilityView({ ...result, valid_until: '2020-01-01T00:00:00Z' }).includes('99'));
  assert.match(availabilityView({ ...result, state: 'unavailable' }), /not published/);
});
test('public contact is clickable, escaped, and hidden when its publication expires', () => {
  const result = { state: 'available', valid_until: new Date(Date.now() + 60000).toISOString(), data: [],
    facility_contact: { label: 'QA Center', phone: '+1 (202) 555-0100', hours: '<Mon-Fri>' } };
  assert.match(availabilityView(result), /href="tel:\+12025550100"/);
  assert.match(availabilityView(result), /&lt;Mon-Fri&gt;/);
  assert.ok(!availabilityView({ ...result, state: 'stale' }).includes('tel:'));
  assert.ok(!availabilityView({ ...result, facility_contact: null }).includes('facility-contact'));
});
test('report pagination uses actual server page size and retains filters', () => {
  const html = reports({ section: 'reports', params: new URLSearchParams('kind=expiry&location=QA&page=2'), data: { data: [{ blood_type: 'O+', component: '<img>', location: 'QA', stock_state: 'expired', units: 2 }], meta: { total: 26, current_page: 2, last_page: 2 }, scope: 'Inventory aggregates', generated_at: '2026-11-09T00:00:00Z' } });
  assert.match(html, /26.*26 of 26/); assert.ok(html.includes('kind=expiry&amp;location=QA')); assert.ok(html.includes('&lt;img&gt;'));
});
