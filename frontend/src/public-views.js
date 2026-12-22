import { escapeHtml as e } from './ui.js';
import { bloodTypes, timestamp } from './workspace-ui.js';

function stockCard(row) {
  return `<li><header><span>Blood type</span><h3>${e(row.blood_type)}</h3></header><dl>
    <div><dt>Component</dt><dd>${e(row.component)}</dd></div>
    <div><dt>Available bags</dt><dd>${e(row.units)}</dd></div>
  </dl></li>`;
}

function facilityContact(contact) {
  if (!contact || (!contact.phone && !contact.hours)) return '';
  const dial = String(contact.phone || '').replace(/[() -]/g, '');
  const phone = /^\+?\d{7,15}$/.test(dial)
    ? `<div><dt>Facility phone</dt><dd><a class="text-link" href="tel:${dial}">${e(contact.phone)}</a></dd></div>` : '';
  const hours = contact.hours ? `<div><dt>Opening hours (PHT)</dt><dd>${e(contact.hours)}</dd></div>` : '';
  return `<section class="facility-contact"><dl>${phone}${hours}</dl></section>`;
}

function validPublication({ data, facility_contact: contact }) {
  const nonempty = value => typeof value === 'string' && !!value.trim();
  if (!Array.isArray(data) || (contact != null && !nonempty(contact.label))) return false;
  const banks = contact?.banks;
  if (banks !== undefined && (!Array.isArray(banks) || !banks.every(nonempty)
      || !banks.includes(contact.label) || new Set(banks).size !== banks.length)) return false;

  const seen = new Set();
  let total = 0;
  for (const row of data) {
    if (!nonempty(row?.location) || (banks && !banks.includes(row.location))
        || !nonempty(row.component) || !bloodTypes.includes(row.blood_type)
        || !Number.isSafeInteger(row.units) || row.units <= 0) return false;
    const group = JSON.stringify([row.location, row.component, row.blood_type]);
    total += row.units;
    if (seen.has(group) || !Number.isSafeInteger(total)) return false;
    seen.add(group);
  }
  return true;
}

export function publicationLifetime(result, elapsed = 0) {
  if (result?.state !== 'available' || !validPublication(result)) return 0;
  const checked = result.checked_at === undefined ? Date.now() : Date.parse(result.checked_at);
  const remaining = Date.parse(result.valid_until) - checked - elapsed;
  return Number.isFinite(remaining) && remaining > 0 ? remaining : 0;
}

export function availabilityView(result, selected = '') {
  const current = publicationLifetime(result) > 0;
  const contact = current ? result.facility_contact : null;
  const groups = new Map();
  for (const label of contact?.banks ?? (contact?.label ? [contact.label] : [])) groups.set(label, []);
  if (current) {
    for (const row of result.data) {
      if (!groups.has(row.location)) groups.set(row.location, []);
      groups.get(row.location).push(row);
    }
  }
  const labels = [...groups.keys()].sort((a, b) => a.localeCompare(b));
  const choice = groups.has(selected) ? selected : '';
  const filter = labels.length > 1 ? `<label class="field">Blood bank<select id="bank-filter"><option value="">All blood banks</option>${labels.map(name =>
    `<option value="${e(name)}"${name === choice ? ' selected' : ''}>${e(name)}</option>`).join('')}</select></label>` : '';
  const toolbar = `<div class="bank-toolbar">${filter}<button class="button secondary" id="refresh-availability">Refresh availability</button></div>`;
  if (!current || !labels.length) {
    const message = result?.state === 'error' ? 'Could not check availability. Please try again.'
      : ['stale', 'available'].includes(result?.state) && !current ? 'Availability needs an update.'
        : 'Current bank counts are not published.';
    return toolbar + `<p role="status" class="bank-empty">${message}</p>`;
  }
  const banks = (choice ? [choice] : labels).map(name => {
    const rows = groups.get(name);
    const total = rows.reduce((sum, row) => sum + row.units, 0);
    return `<section class="bank-result"><header><h2>${e(name)}</h2><strong>${e(total)} ${total === 1 ? 'bag' : 'bags'} available</strong></header>
      ${rows.length ? '<ul class="availability-grid" aria-label="Available blood bags">' + rows.map(stockCard).join('') + '</ul>' : ''}
      ${contact?.label === name ? facilityContact(contact) : ''}</section>`;
  }).join('');
  const checked = result.checked_at || result.published_at;
  const note = checked ? `Checked ${e(timestamp(checked))} · ` : '';
  return toolbar + `<div aria-live="polite">${banks}</div><p class="bank-note">${note}Counts do not reserve a bag or guarantee release.</p>`;
}
