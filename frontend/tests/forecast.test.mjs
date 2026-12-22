import test from 'node:test';
import assert from 'node:assert/strict';
import { releaseForecast } from '../src/forecast-views.js';

const ready = () => ({ data: { status: 'ready', scope: { blood_type: 'O+', component: 'Test component', location: 'Test location' }, generated_at: '2026-12-01T00:00:00Z', cutoff_date: '2026-11-30', model: { name: 'Ridge', version: 'test-v1' }, evaluation: { selected_method: 'baseline', model_mae: 2, baseline_mae: 1, validation_from: '2026-11-24', validation_to: '2026-11-30' }, history: [{ date: '2026-11-30', units: 2 }], forecast: Array.from({ length: 7 }, (_, i) => ({ date: `2026-12-0${i + 1}`, units: 2.5 })) } });
test('weekly totals and accessible daily values handle zero estimates', () => {
  const response = ready();
  assert.match(releaseForecast({ data: response }), /17\.50 units/);
  for (const day of response.data.forecast) day.units = 0;
  const html = releaseForecast({ data: response });
  assert.match(html, /0\.00 units/);
  assert.equal(html.match(/max="1" value="0"/g).length, 7);
  assert.equal(html.match(/class="sr-only">units/g).length, 7);
});

test('unverified history shows recorded activity without estimating releases', () => {
  const data = { status: 'insufficient_data', scope: ready().data.scope, activity: { from: '2025-12-02', through: '2026-12-01', units: 3, release_days: 2, last_seven_days: 1 } };
  const html = releaseForecast({ data: { data } });
  assert.match(html, /Test location/);
  assert.match(html, /Days with releases<\/dt><dd>2/);
  assert.match(html, /last 7 completed days<\/dt><dd>1/);
  assert.doesNotMatch(html, /Next seven days/);
});

test('forecasts show real estimates, baseline selection, evaluation and advisory limits', () => {
  const html = releaseForecast({ data: ready() });
  assert.match(html, /Recent-average baseline/);
  assert.match(html, /2\.50/);
  assert.match(html, /not unmet demand/);
  assert.match(html, /does not guarantee future performance/);
  assert.match(html, /ops-cards/);
  assert.doesNotMatch(html, /accuracy|confidence interval/i);
});
test('insufficient, stale and unavailable states never show old predictions', () => {
  for (const status of ['insufficient_data', 'stale', 'unavailable']) {
    const response = ready(); response.data.status = status;
    const html = releaseForecast({ data: response });
    assert.match(html, /No current prediction is shown/);
    assert.doesNotMatch(html, /2\.50|Next seven days/);
  }
});
test('forecast scope and server messages are escaped', () => {
  const response = ready(); response.data.scope.location = '<img src=x onerror=alert(1)>';
  assert.doesNotMatch(releaseForecast({ data: response }), /<img/);
  assert.match(releaseForecast({ data: { data: { status: 'unavailable', message: '<script>bad</script>' } } }), /&lt;script&gt;/);
});
test('malformed forecasts fail safely instead of displaying invented values', () => {
  const response = ready(); response.data.forecast[0].units = -1;
  assert.throws(() => releaseForecast({ data: response }), /Invalid forecast/);
  assert.throws(() => releaseForecast({ data: { data: { status: 'unknown' } } }), /Invalid forecast/);
});
