import { escapeHtml as e } from './ui.js';
import { timestamp } from './workspace-ui.js';

function stockCard(row) {
  return `<li><h2>${e(row.blood_type)}</h2><dl>
    <div><dt>Component</dt><dd>${e(row.component)}</dd></div>
    <div><dt>Location</dt><dd>${e(row.location)}</dd></div>
    <div><dt>Published units</dt><dd>${e(row.units)}</dd></div>
  </dl></li>`;
}

export function availabilityView(result) {
  const current = result.state === 'available' && Date.parse(result.valid_until) > Date.now();
  const stale = result.state === 'stale' || (result.state === 'available' && !current);
  const error = result.state === 'error';
  const title = error ? 'Unable to check availability' : stale ? 'Availability needs an update'
    : !current ? 'Availability is not published' : result.data.length ? 'Published stock' : 'No units in this publication';
  const details = error ? 'Check your connection and try again.'
    : current ? 'Contact the repository to confirm availability before travelling. Published counts do not reserve a unit.'
    : 'Contact the repository for current stock information, or check again later.';
  const published = result.published_at && (current || stale)
    ? `<p class="publication-time">Last published ${e(timestamp(result.published_at))}</p>` : '';
  return `<header class="availability-intro"><p class="eyebrow">DAVAO DEL SUR</p><h1>Blood availability</h1></header>
    <section class="publication-status" aria-labelledby="publication-heading">
      <div><h2 id="publication-heading">${title}</h2><p>${details}</p>${published}</div>
      <button class="button secondary" id="refresh-availability">${error ? 'Try again' : 'Refresh availability'}</button>
    </section>${current && result.data.length ? '<ul class="availability-grid" aria-label="Published stock counts">' + result.data.map(stockCard).join('') + '</ul>' : ''}`;
}
