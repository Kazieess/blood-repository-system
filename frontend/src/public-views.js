import { escapeHtml as e, icon } from './ui.js';
import { timestamp } from './workspace-ui.js';

function stockCard(row) {
  return `<li><header><span>Blood type</span><h3>${e(row.blood_type)}</h3></header><dl>
    <div><dt>Component</dt><dd>${e(row.component)}</dd></div>
    <div><dt>Facility</dt><dd>${e(row.location)}</dd></div>
    <div><dt>Published units</dt><dd>${e(row.units)}</dd></div>
  </dl></li>`;
}

function facilityContact(contact) {
  if (!contact || (!contact.phone && !contact.hours)) return '';
  const dial = String(contact.phone || '').replace(/[() -]/g, '');
  const phone = /^\+?\d{7,15}$/.test(dial)
    ? `<div><dt>Facility phone</dt><dd><a class="text-link" href="tel:${dial}">${e(contact.phone)}</a></dd></div>` : '';
  const hours = contact.hours ? `<div><dt>Opening hours (PHT)</dt><dd>${e(contact.hours)}</dd></div>` : '';
  return `<section class="facility-contact"><h2>${e(contact.label)}</h2><dl>${phone}${hours}</dl></section>`;
}

export function publicationLifetime(result, elapsed = 0) {
  if (result.state !== 'available') return 0;
  const checked = result.checked_at === undefined ? Date.now() : Date.parse(result.checked_at);
  const remaining = Date.parse(result.valid_until) - checked - elapsed;
  return Number.isFinite(remaining) && remaining > 0 ? remaining : 0;
}

export function availabilityView(result) {
  const current = publicationLifetime(result) > 0;
  const stale = result.state === 'stale' || (result.state === 'available' && !current);
  const error = result.state === 'error';
  const title = error ? 'Unable to load the update' : stale ? 'This publication needs an update'
    : !current ? 'Stock counts are not published yet' : result.data.length ? 'Published stock' : 'No units in this publication';
  const details = error ? 'Check your connection, then try again to load the latest stock counts.'
    : stale ? 'The previous update has expired. Contact the repository for current stock information.'
    : current ? 'Counts reflect the time of publication. A listed unit cannot be reserved here.'
    : 'The repository has no public stock update to show. Contact the facility directly if you need a count today.';
  const published = result.published_at && (current || stale)
    ? `<p class="stock-time">${icon('clock')} Last published ${e(timestamp(result.published_at))}</p>` : '';
  return `<section class="stock-panel${current ? ' stock-panel-current' : ''}" aria-labelledby="publication-heading">
      <div class="stock-message">
        <span class="stock-symbol">${icon(error ? 'info' : current ? 'drop' : 'clock')}</span>
        <h2 id="publication-heading">${title}</h2><p>${details}</p>${published}${current ? `<p class="publication-time">Valid until ${e(timestamp(result.valid_until))}</p>` : ''}
        <button class="button secondary" id="refresh-availability">${error ? 'Try again' : 'Refresh availability'}</button>
      </div>
      ${current ? '' : '<img class="stock-art" src="/assets/images/repository-drop.png" width="960" height="640" alt="">'}
    </section>${current ? facilityContact(result.facility_contact) : ''}${current && result.data.length ? '<ul class="availability-grid" aria-label="Published stock counts">' + result.data.map(stockCard).join('') + '</ul>' : ''}`;
}
