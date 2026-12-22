import { escapeHtml as e } from './ui.js';
import { heading } from './components.js';
import { records, notice } from './operations-views.js';
import { timestamp } from './workspace-ui.js';

const number = value => typeof value === 'number' && Number.isFinite(value) && value >= 0 ? value.toFixed(2) : 'Not available';
const panel = html => `<section class="panel padded section-gap">${html}</section>`;
export function releaseForecast({ data: response }) {
  const data = response?.data;
  if (!data || !['ready', 'insufficient_data', 'stale', 'unavailable'].includes(data.status)) throw new Error('Invalid forecast response.');
  const intro = heading('INVENTORY PLANNING', 'Recorded release forecast', 'A seven-day planning estimate for one blood type, component, and location.', '<button class="button secondary" data-command="retry">Refresh</button>');
  const limits = notice('Advisory only. Recorded releases represent fulfilled usage, not unmet demand or confirmed transfusions. Forecasts do not authorize blood release, determine eligibility, or change public availability.');
  if (data.status !== 'ready') {
    const titles = { insufficient_data: 'More verified history is needed', stale: 'This forecast needs an update', unavailable: 'Forecast unavailable' };
    const activity = data.activity;
    const progress = activity && data.scope ? panel(`<h2>${e(data.scope.blood_type)} · ${e(data.scope.component)} · ${e(data.scope.location)}</h2>
      <p>Recorded activity from ${e(activity.from)} through ${e(activity.through)} (PHT)</p>
      <dl class="details-grid"><div><dt>Bags released in the last 7 completed days</dt><dd>${e(activity.last_seven_days)}</dd></div>
      <div><dt>Bags released in the last 365 days</dt><dd>${e(activity.units)}</dd></div>
      <div><dt>Days with releases</dt><dd>${e(activity.release_days)}</dd></div></dl>
      <p>Days without entries may have missing records. Confirm recording coverage before training.</p>`) : '';
    return intro + limits + progress + panel(`<h2>${titles[data.status]}</h2><p>${e(data.message || 'Ask the data administrator to check the historical coverage and training run.')}</p><p>No current prediction is shown. Continue using the recorded inventory and stock alerts available to your account.</p>`);
  }
  if (!Array.isArray(data.forecast) || data.forecast.length !== 7 || data.forecast.some(row => !Number.isFinite(row.units) || row.units < 0)) throw new Error('Invalid forecast values.');
  const scope = data.scope || {};
  const evaluation = data.evaluation || {};
  const history = Array.isArray(data.history) ? data.history : [];
  const selected = evaluation.selected_method === 'ridge' ? 'Trained ridge regression' : evaluation.selected_method === 'baseline' ? 'Recent-average baseline' : data.model?.name || 'Recorded model';
  const total = data.forecast.reduce((sum, row) => sum + row.units, 0);
  const peak = Math.max(...data.forecast.map(row => row.units));
  const chart = panel(`<h2>Next seven days</h2>
    <p class="forecast-total">Estimated releases · <strong>${number(total)} units</strong> over seven days</p>
    <p>Daily estimates use Philippine dates. Decimals express expected counts. Bars compare days against the largest daily estimate.</p>
    <ol class="forecast-series">${data.forecast.map(row => `<li>
      <span>${e(row.date)}</span>
      <meter aria-hidden="true" min="0" max="${peak || 1}" value="${row.units}"></meter>
      <strong>${number(row.units)} <span class="sr-only">units</span></strong>
    </li>`).join('')}</ol>`);
  return intro + limits + panel(`<h2>${e(scope.blood_type)} · ${e(scope.component)} · ${e(scope.location)}</h2><dl class="details-grid"><div><dt>Generated</dt><dd>${e(timestamp(data.generated_at))}</dd></div><div><dt>History through (Philippine date)</dt><dd>${e(data.cutoff_date)}</dd></div><div><dt>Selected method</dt><dd>${e(selected)}</dd></div><div><dt>Model version</dt><dd>${e(data.model?.version)}</dd></div></dl>`)
    + chart
    + panel(`<h2>Historical evaluation</h2><p>Mean absolute error (MAE) is the average error in units on later historical dates. Lower is better. This comparison supports method selection. It does not guarantee future performance.</p><dl class="details-grid"><div><dt>Trained model MAE</dt><dd>${number(evaluation.model_mae)}</dd></div><div><dt>Baseline MAE</dt><dd>${number(evaluation.baseline_mae)}</dd></div><div><dt>Evaluation dates</dt><dd>${e(evaluation.validation_from)} to ${e(evaluation.validation_to)}</dd></div></dl>`) + panel(`<h2>Recent recorded releases</h2>${records(['Date (Philippine time)', 'Recorded units'], history.map(row => [e(row.date), number(row.units)]), 'Recent aggregate recorded releases')}`);
}
