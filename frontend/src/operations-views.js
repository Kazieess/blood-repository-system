import { escapeHtml as e } from './ui.js';
import { heading, records } from './components.js';
export { records };
import { bloodTypes, timestamp, pager } from './workspace-ui.js';

export const labels = { forecasts: 'Release forecast', reports: 'Inventory reports', 'donation-reports': 'Donation reports', publications: 'Public availability', staff: 'Staff accounts', trace: 'Linked blood units', donations: 'Donation history', inventory: 'Blood inventory', alerts: 'Stock alerts', 'stock-rules': 'Stock rules', assignments: 'Staff assignments', clinical: 'Clinical records', catalog: 'Laboratory catalog', backups: 'Backup & recovery' };
export const titleCase = value => String(value ?? '').replaceAll('_', ' ').replace(/\b\w/g, letter => letter.toUpperCase());
export const action = (label, op, id = '', primary = false) => `<button type="button" class="button ${primary ? 'primary' : 'secondary'}" data-op="${e(op)}" data-id="${e(id)}">${e(label)}</button>`;
export const notice = text => `<p class="notice">${e(text)}</p>`;
export function input(name, label, value = '', type = 'text', extra = '') {
  return `<label class="field" data-label="${e(label)}">${e(label)}<input name="${e(name)}" type="${e(type)}" value="${e(value ?? '')}" ${extra}><span class="field-error" data-error="${e(name)}"></span></label>`;
}
export function area(name, label, value = '', extra = '') {
  return `<label class="field full" data-label="${e(label)}">${e(label)}<textarea name="${e(name)}" rows="3" ${extra}>${e(value ?? '')}</textarea><span class="field-error" data-error="${e(name)}"></span></label>`;
}
export function select(name, label, choices, value = '', extra = '') {
  return `<label class="field" data-label="${e(label)}">${e(label)}<select name="${e(name)}" ${extra}>${choices.map(item => { const [key, text] = Array.isArray(item) ? item : [item, titleCase(item)]; return `<option value="${e(key)}" ${String(key) === String(value) ? 'selected' : ''}>${e(text)}</option>`; }).join('')}</select><span class="field-error" data-error="${e(name)}"></span></label>`;
}
export function checkbox(name, label, checked = false, extra = '') {
  return `<label class="checkbox-field full" data-label="${e(label)}"><input type="checkbox" name="${e(name)}" ${checked ? 'checked' : ''} ${extra}><span>${e(label)}<span class="field-error" data-error="${e(name)}"></span></span></label>`;
}
export const reason = () => area('reason', 'Reason / recordkeeping context', '', 'required minlength="3" maxlength="500"');
export function phtInput(instant, includeSeconds = false) {
  if (!instant) return '';
  if (Number.isNaN(new Date(instant).getTime())) return '';
  const parts = Object.fromEntries(new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(instant)).map(item => [item.type, item.value]));
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}${includeSeconds && parts.second !== '00' ? ':' + parts.second : ''}`;
}
const filters = (section, fields, reset = section) => `<form class="filters" data-filter-form="${e(section)}">${fields}<button class="button secondary">Apply filters</button><a href="#/${e(reset)}" class="text-link">Reset</a></form>`;
const wrap = html => `<section class="panel padded">${html}</section>`;
function paging(result, params, section) { return pager(result.meta, params, section, result.data.length); }

export function donations(state, canWrite) {
  const { donor, data, id, params } = state;
  return `<a class="back-link" href="#/donors/${e(id)}">Back to donor profile</a>${heading('RECORDED DONATIONS', donor.name, `${data.completed_count} recorded completed donations. Historical coverage may be incomplete.`, canWrite ? action('Record donation', 'donation-new', '', true) : '')}${notice('Each entry records an actual completed event from its documentary source. Counts do not establish eligibility or an approved donation interval.')}${wrap(filters(`donations/${id}`, input('from', 'From date', params.get('from'), 'date') + input('to', 'To date', params.get('to'), 'date') + select('status', 'State', [['', 'All states'], 'completed', 'voided'], params.get('status')), `donations/${id}`) + records(['Reference', 'Donation date', 'Collection location', 'State', 'Action'], data.data.map(item => [e(item.reference), e(item.donated_on), e(item.location), e(titleCase(item.status)), canWrite ? action('Correct / void', 'donation-edit', item.id) : 'Read only']), 'Recorded donation events') + paging(data, params, `donations/${id}`))}`;
}
function stockOverview({ available_total: total, available_by_type: counts }) {
  const summary = notice(`Usable units across all inventory: ${total}. Includes verified, unexpired Available units linked to a completed donation.`);
  if (!counts) return summary;
  const links = bloodTypes.map(type => {
    const count = counts[type] ?? 0;
    return `<a href="#/inventory?status=available&amp;blood_type=${encodeURIComponent(type)}" aria-label="${type}, ${e(count)} available units">
      <strong>${type}</strong><span>${e(count)}</span>
      <meter aria-hidden="true" min="0" max="${e(total || 1)}" value="${e(count)}"></meter>
    </a>`;
  });
  return `${summary}<nav aria-label="Available stock by blood type">
    <p class="stock-caption">Bars show each type’s share of available stock. Select a type to replace the filters.</p>
    <div class="stock-types">${links.join('')}</div>
  </nav>`;
}

function stockState(item) {
  if (item.stock_state) return item.stock_state;
  if (item.expired && !['released', 'discarded'].includes(item.status)) return 'expired';
  return item.status === 'available' ? 'unconfirmed' : item.status;
}

export function stockLabel(item) {
  const state = stockState(item);
  const recorded = state === 'expired' && ['spoiled', 'quarantined'].includes(item.status);
  return recorded ? `${titleCase(state)} (${titleCase(item.status)})` : titleCase(state);
}

function stockBadge(item) {
  const warning = ['expired', 'unverified', 'unconfirmed', 'spoiled'].includes(stockState(item));
  return `<span class="badge ${warning ? 'danger' : 'muted'}">${e(stockLabel(item))}</span>`;
}

export function inventory(state, canWrite) {
  const { data, params } = state;
  const activeFilters = ['q', 'blood_type', 'status', 'component', 'location', 'expires_before'].filter(key => params.get(key)).length;
  const fields = input('q', 'Exact bag reference', params.get('q'), 'search', 'maxlength="80"') +
    select('blood_type', 'Blood type', [['', 'All types'], ...bloodTypes.map(value => [value, value])], params.get('blood_type')) +
    select('status', 'State', [['', 'All states'], 'available', 'pending', 'quarantined', 'spoiled', 'expired', 'released', 'discarded'], params.get('status')) +
    input('component', 'Component', params.get('component'), 'text', 'maxlength="80"') +
    input('location', 'Location', params.get('location'), 'text', 'maxlength="100"') +
    input('expires_before', 'Expires on or before (PHT)', phtInput(params.get('expires_before')), 'datetime-local');
  const controls = `<details class="inventory-filters"${activeFilters ? ' open' : ''}><summary>Filter inventory${activeFilters ? ` (${activeFilters} active)` : ''}</summary>${filters('inventory', fields)}</details>
    <div class="ops-links">
      <strong>${e(data.meta.total)} matching units · Earliest expiry first</strong>
      <a class="button secondary" href="#/inventory?status=available">All available</a>
      <a class="button secondary" href="#/inventory?status=expired">Expired</a>
      ${activeFilters ? '<a class="button secondary" href="#/inventory">Clear filters</a>' : ''}
    </div>`;
  const rows = data.data.map(item => [
    e(item.reference), `${e(item.blood_type)} · ${e(item.component)}`, e(item.location),
    e(timestamp(item.expires_at)), stockBadge(item),
    `<a class="button secondary" href="#/inventory/${e(item.id)}" aria-label="Open unit ${e(item.reference)}">Open unit</a>`,
  ]);
  const list = records(['Bag reference', 'Blood / component', 'Location', 'Expiry (PHT)', 'State', 'Record'], rows, 'Persistent blood inventory');
  return `${heading('STAFF WORKSPACE', 'Blood inventory', 'Search by bag reference or filter units by state, location, and expiry. Staff determine suitability and release.', canWrite ? action('Register unit', 'unit-new', '', true) : '')}${stockOverview(data)}${wrap(controls + list + paging(data, params, 'inventory'))}`;
}
export function unit(state, canWrite) {
  const item = state.data.data;
  const sourceControl = canWrite && item.source_linked === false && ['pending', 'available'].includes(item.status) ? action('Link source donation', 'unit-source', item.id) : '';
  const controls = canWrite && item.allowed_actions?.length ? action('Record stock action', 'unit-action', item.id, true) : '';
  const guidance = {
    pending: item.allowed_actions?.includes('verify') ? 'Choose Record stock action, then Verify and mark available after authorized verification.' : 'Availability requires a completed donation link and authorized verification before expiry.',
    quarantined: 'Quarantined bags are excluded from availability. This workflow does not allow clearing quarantine.'
  };
  return `<a class="back-link" href="#/inventory">Back to inventory</a>${heading('UNIT RECORD', item.reference, `${item.blood_type} · ${item.component} · ${item.location}`, controls + sourceControl)}${notice(stockState(item) === 'expired' ? 'This unit is expired and excluded from available stock.' : guidance[item.status] || 'Expiry order is a recordkeeping aid. It does not authorize suitability or release.')}${wrap(`<dl class="details-grid"><div><dt>State</dt><dd>${stockBadge(item)}</dd></div><div><dt>Saved version</dt><dd>${item.version}</dd></div><div><dt>Collected (PHT)</dt><dd>${e(timestamp(item.collected_at))}</dd></div><div><dt>Expires (PHT)</dt><dd>${e(timestamp(item.expires_at))}</dd></div><div><dt>Verification recorded</dt><dd>${item.verified_at ? e(timestamp(item.verified_at)) : 'Not recorded'}</dd></div><div><dt>Quantity</dt><dd>One tracked unit</dd></div><div><dt>Source donation</dt><dd>${item.source_linked ? 'Linked' : 'Not linked; unavailable for release'}</dd></div></dl>`)}<section class="panel padded section-gap"><h2>Stock history</h2>${records(['Action', 'Staff reference', 'Reason', 'Time'], item.history.map(row => [e(titleCase(row.action)), e(row.actor_id), e(row.reason), e(timestamp(row.created_at))]), 'Inventory history')}</section>`;
}
export function assignments(state) {
  const { id, data, params } = state;
  if (!id) return `${heading('RED CROSS ADMINISTRATION', 'Assign access with intent.', 'This queue shows record references without revealing unassigned donor details.')}${wrap(filters('assignments', input('donor_id', 'Exact donor reference', params.get('donor_id'), 'search')) + records(['Donor reference', 'Assignment records', 'Manage'], data.data.map(row => [e(row.id), e(row.assignments_count), `<a href="#/assignments/${e(row.id)}" class="button secondary">Manage assignments</a>`]), 'Reference-only assignment queue') + paging(data, params, 'assignments'))}`;
  const staff = state.directory.staff;
  return `<a class="back-link" href="#/assignments">Back to assignment queue</a>${heading('RECORD ACCESS', 'Staff assignments', id, action('Assign staff', 'assignment-new', '', true))}${notice('Ordinary assignment grants permitted donor and donation access. Clinical read, write and review grants are separate. Revocation applies to subsequent requests.')}${wrap(records(['Staff', 'State', 'Clinical grants', 'Manage'], data.data.map(row => [e(staff.find(person => person.id === row.user_id)?.name ?? `Staff ${row.user_id}`), row.active ? 'Active' : 'Revoked', e(row.clinical_permissions?.join(', ') || 'None'), action(row.active ? 'Edit / revoke' : 'Edit / restore', 'assignment-edit', row.user_id)]), 'Donor access assignments'))}`;
}
export const smsFeedback = {
  queued: 'SMS queued. Check TextBee for delivery.',
  pending: 'SMS requested. Check TextBee before taking further action.',
  unknown: 'SMS status unknown. Check TextBee for delivery.',
  quota: 'TextBee limit reached. Try after the quota resets.',
  rejected: 'SMS unavailable. Check the TextBee key and device before retrying.'
};

function alertActions(row, enabled) {
  if (!row.open) return row.acknowledged_at ? `Acknowledged ${e(timestamp(row.acknowledged_at))}` : 'Resolved';
  const status = row.sms_status;
  const note = status ? `<small class="cell-note">${e(smsFeedback[status] || smsFeedback.unknown)}</small>` : '';
  if (row.acknowledged_at) return `Acknowledged ${e(timestamp(row.acknowledged_at))}${note}`;
  const canText = enabled === true && (!status || ['quota', 'rejected'].includes(status));
  return `<div class="ops-actions">${action('Acknowledge', 'acknowledge', row.id)}${canText ? action('Text me', 'sms', row.id) : ''}</div>${note}`;
}

export function alerts(state, canManage) {
  const { data, params } = state;
  return `${heading('STAFF AWARENESS', 'Stock alerts', `${data.configured_scopes} active stock scopes include your account.`, canManage ? '<a class="button secondary" href="#/stock-rules">Configure rules</a>' + action('Reconcile now', 'reconcile') : '')}${notice('Alerts use configured thresholds and verified usable stock. Acknowledgement records awareness; it does not resolve a shortage. The scheduler also evaluates expiry.')}${wrap(records(['Scope', 'Condition', 'Available / threshold', 'Updated', 'Awareness'], data.data.map(row => [`${e(row.blood_type)} · ${e(row.component)}<small class="cell-note">${e(row.location)}</small>`, `${e(titleCase(row.condition))} · ${row.open ? 'Open' : 'Resolved'}`, `${row.available_count} / ${row.threshold}`, e(timestamp(row.updated_at)), alertActions(row, data.sms_enabled)]), 'Recipient-scoped shortage alerts') + paging(data, params, 'alerts'))}`;
}
export function stockRules(state) {
  const { data, params } = state;
  return `${heading('ALERT CONFIGURATION', 'Stock rules', 'Set an approved threshold and responsible recipients for each exact scope.', action('Add rule', 'rule-new', '', true))}${notice('No thresholds are assumed. Zero available is out-of-stock; a positive count at or below your threshold is low stock. Scope names must match inventory exactly.')}${wrap(records(['Scope', 'Threshold', 'Recipients', 'State', 'Manage'], data.data.map(row => [`${e(row.blood_type)} · ${e(row.component)}<small class="cell-note">${e(row.location)}</small>`, row.threshold, e(row.recipient_ids.map(id => data.staff.find(item => item.id === id)?.name ?? `Staff ${id}`).join(', ')), row.active ? 'Active' : 'Disabled', `<div class="ops-actions">${action('Edit rule', 'rule-edit', row.id)}${row.can_delete ? action('Delete rule', 'rule-delete', row.id) : ''}</div>`]), 'Configured stock scopes') + paging(data, params, 'stock-rules'))}`;
}
export function clinicalCategories(grants) {
  return ['screening', 'laboratory', 'eligibility'].filter(key => grants.includes(key + '.read') || grants.includes(key + '.write'));
}

export function clinical(state, user) {
  const { donor, id, category, data } = state;
  const grants = donor.clinical_permissions ?? [];
  const can = action => grants.includes(`${category}.${action}`);
  const missingFields = category === 'laboratory' && !data.catalog.length;
  const create = can('write') && !missingFields ? action('Record entry', 'clinical-new', '', true) : '';
  const tabs = clinicalCategories(grants).map(value =>
    `<a class="button secondary" href="#/clinical/${e(id)}?category=${value}" ${value === category ? 'aria-current="page"' : ''}>${titleCase(value)}</a>`
  ).join('');
  const header = `<a class="back-link" href="#/donors/${e(id)}">Back to donor profile</a>
    ${heading('RESTRICTED CLINICAL RECORDS', `${titleCase(category)} · ${donor.name}`, 'Staff-recorded information and source references. No automated clinical interpretation.', create)}
    <nav class="ops-tabs" aria-label="Clinical categories">${tabs}</nav>
    ${missingFields ? notice('The laboratory catalog is empty. A Red Cross Administrator must define approved fields before a result can be recorded.') : ''}`;
  if (!can('read')) {
    return header + notice('Entry only. Your assignment permits new submissions. Viewing existing entries and revision history requires separate access.');
  }
  return `${header}${data.data.length ? data.data.map(item => `<article class="panel padded section-gap"><div class="section-heading"><div><h2>${e(item.source_reference)}</h2><p>${e(timestamp(item.observed_at))} · ${e(titleCase(item.status))} · Version ${item.version}</p></div><div class="ops-actions">${can('write') ? action('Correct entry', 'clinical-edit', item.id) : ''}${can('review') && item.status === 'recorded' && (data.allow_self_review || item.updated_by !== user.id) ? action('Review entry', 'clinical-review', item.id) : ''}${action('Revision history', 'clinical-history', item.id)}</div></div>${clinicalValues(item.payload)}<p class="workspace-muted">Recorded by staff ${e(item.recorded_by)} · Latest editor ${e(item.updated_by)}${item.reviewed_by ? ` · Reviewed by staff ${e(item.reviewed_by)} on ${e(timestamp(item.reviewed_at))}` : ' · Awaiting review'}</p></article>`).join('') : wrap('<div class="empty-state"><h2>No clinical entries recorded.</h2><p>Only permitted staff can enter or view this category.</p></div>')}${paging(data, state.params, `clinical/${id}`)}`;
}
export function clinicalValues(payload) {
  const definitions = payload.definitions ?? [];
  return `<dl class="details-grid">${payload.decision ? `<div><dt>Staff-recorded decision</dt><dd>${e(titleCase(payload.decision))}</dd></div>` : ''}${payload.deferred_until ? `<div><dt>Staff-entered deferral date</dt><dd>${e(payload.deferred_until)}</dd></div>` : ''}${Object.entries(payload.results ?? {}).map(([key, value]) => { const definition = definitions.find(field => field.key === key); return `<div><dt>${e(definition?.label ?? key)}</dt><dd>${e(value ?? 'Not entered')} ${e(definition?.unit ?? '')}${definition?.reference_text ? `<small class="cell-note">Reference supplied: ${e(definition.reference_text)}</small>` : ''}</dd></div>`; }).join('')}<div class="full"><dt>Recorded notes</dt><dd class="ops-preserve">${e(payload.notes || 'None')}</dd></div></dl>`;
}
export function catalog(state) {
  return `${heading('CLINICAL DEFINITIONS', 'Laboratory catalog', 'Define approved recording fields. This catalog does not contain patient results.', action('Add definition', 'catalog-new', '', true))}${notice('No test panels or reference ranges are supplied by the application. Configure only approved definitions; changes are versioned and existing entries retain their recorded definitions.')}${wrap(records(['Key / label', 'Format', 'Units / reference', 'State', 'Manage'], state.data.data.map(row => [`${e(row.label)}<small class="cell-note">${e(row.key)}</small>`, e(row.format), `${e(row.unit ?? '')}<small class="cell-note">${e(row.reference_text ?? '')}</small>`, row.active ? 'Active' : 'Inactive', action('Edit definition', 'catalog-edit', row.id)]), 'Approved laboratory definitions'))}`;
}
export function backups(state) {
  const { data, params } = state;
  return `${heading('TECHNICAL CONTINUITY', 'Backup & recovery', 'Encrypted database snapshots and verified isolated restore copies.', data.supported ? action('Create snapshot', 'backup-new', '', true) : '')}${notice(data.supported ? `Local SQLite adapter. Backup schedule: ${data.schedule_pht ? data.schedule_pht + ' PHT' : 'not configured'}. Keep the application key separately; a database backup alone cannot recover encrypted information.` : 'The configured database adapter is not supported for backup/recovery yet. No MySQL backup verification is claimed.')}${notice('Recovery creates a new private isolated copy and checks database integrity, relationships and snapshot counts. It never replaces the running database. Code, environment secrets and offsite recovery are separate responsibilities.')}${wrap(records(['Backup reference', 'Result / size', 'Completed', 'Last restore verification', 'Action'], data.data.map(row => [e(row.id), `${e(titleCase(row.status))} · ${Number(row.bytes).toLocaleString()} bytes${row.error_code ? `<small class="cell-note">${e(row.error_code)}</small>` : ''}`, e(timestamp(row.completed_at)), row.verified_at ? `${e(timestamp(row.verified_at))}<small class="cell-note">Copy ${e(row.restore_copy)}</small>` : 'Not performed', data.supported && row.status === 'completed' ? action('Restore isolated copy', 'backup-restore', row.id) : data.supported ? 'Inspect run status' : 'Restore unavailable']), 'Private backup runs') + paging(data, params, 'backups'))}`;
}

export function trace({ donor, id, data, params }) {
  return '<a class="back-link" href="#/donors/' + e(id) + '">Back to donor profile</a>' + heading('TRACEABILITY', donor.name, 'Blood units linked to recorded donations. Clinical values remain in the restricted clinical workspace.') + wrap(records(['Donation reference', 'Bag reference', 'Component', 'State', 'Record'], data.data.map(row => [e(row.donation_reference), e(row.reference), e(row.component), stockBadge(row), '<a class="button secondary" href="#/inventory/' + e(row.id) + '">Open unit</a>']), 'Linked blood units') + paging(data, params, 'trace/' + id));
}
