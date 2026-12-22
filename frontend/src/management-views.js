import { escapeHtml as e } from './ui.js';
import { heading } from './components.js';
import { bloodTypes, timestamp, pager } from './workspace-ui.js';
import { input, select, records, action, notice } from './operations-views.js';
const wrap = html => '<section class="panel padded">' + html + '</section>';
export function reports({ data, params, section }) {
  const donations = section === 'donation-reports';
  const kind = donations ? 'donations' : params.get('kind') || 'inventory';
  const columns = donations ? ['donated_on', 'status', 'units'] : ['blood_type', 'component', 'location', 'stock_state', 'units'];
  const titles = donations ? ['Donation date', 'State', 'Events'] : ['Blood type', 'Component', 'Location', 'State', 'Units'];
  const groups = new Map();
  let total = 0;
  for (const row of data.data) {
    const state = donations ? row.status : row.stock_state;
    const count = Number(row.units);
    if (!/^\d+$/.test(String(row.units)) || !Number.isSafeInteger(count)) throw new Error('Invalid report count.');
    groups.set(state, (groups.get(state) || 0) + count);
    total += count;
  }
  const { total: groupCount, export_limit: limit } = data.meta;
  const overLimit = Number.isSafeInteger(limit) && groupCount > limit;
  const download = groupCount && !overLimit ? action('Download filtered CSV', 'report-export') : '';
  const exportHint = overLimit
    ? notice(`This report has ${groupCount.toLocaleString('en-PH')} groups. Narrow the filters to ${limit.toLocaleString('en-PH')} groups or fewer to download a CSV.`)
    : '';
  const quantity = data.meta.filtered_quantity;
  const allPages = Number.isSafeInteger(quantity) && quantity >= 0
    ? `<p class="report-total"><strong>${quantity.toLocaleString('en-PH')}</strong> ${donations ? 'donation events' : 'units'} across all filtered pages</p>` : '';
  const summary = groups.size ? `<section class="report-summary" aria-label="Report breakdown">
    ${allPages}
    <h2>This page · ${total} ${donations ? 'donation events' : 'units'}</h2>
    <dl>${[...groups].map(([state, count]) => `<div><dt>${e(state)}</dt><dd>${count}</dd></div>`).join('')}</dl>
    <p>Counts cover the displayed groups.${download ? ' The CSV includes all pages for the applied filters.' : ''}</p>
  </section>` : '';
  const dateField = donations ? 'Donation' : kind === 'expiry' ? 'Expiry' : 'Collection';
  const filters = `<form class="filters" data-filter-form="${section}">
    ${donations ? '' : select('kind', 'Report', ['inventory', 'expiry'], kind)}
    ${donations ? '' : select('blood_type', 'Blood type', [['', 'All blood types'], ...bloodTypes], params.get('blood_type'))}
    ${input('from', 'From date', params.get('from'), 'date')}
    ${input('to', 'To date', params.get('to'), 'date')}
    ${input('location', 'Exact location', params.get('location'), 'text', 'maxlength="100"')}
    <button class="button secondary">Apply filters</button>
    <a class="button secondary" href="#/${section}${kind === 'expiry' ? '?kind=expiry' : ''}">Reset filters</a>
    <span class="filter-status" role="status"></span>
  </form>`;
  const rows = data.data.map(row => columns.map(key => e(row[key])));
  const pagination = pager({ ...data.meta, from: data.meta.from ?? (data.meta.current_page - 1) * 25 + 1 }, params, section, rows.length);
  return heading('REPORTS', donations ? 'Assigned donation totals' : 'Inventory & expiry reports', data.scope, download)
    + notice(`Generated ${timestamp(data.generated_at)}. ${dateField} dates in Philippine time apply to these results.`)
    + wrap(filters + exportHint + summary + (rows.length ? records(titles, rows, 'Filtered report aggregates')
      : `<div class="empty-state"><h2>${data.meta.total ? 'No groups on this page' : 'No matching report groups'}</h2><p>${data.meta.total ? 'Return to the first page to review the current results.' : 'Adjust the date range or reset the filters.'}</p></div>`) + pagination);
}
export function publications({ data }) {
  const labels = new Map([
    ['available', 'Published'], ['stale', 'Stale'], ['withdrawn', 'Withdrawn'], ['superseded', 'Replaced'],
  ]);
  const rows = data.data.map(row => [
    e(timestamp(row.published_at)), e(timestamp(row.valid_until)), labels.get(row.state) ?? 'Status unavailable',
    ['available', 'stale'].includes(row.state) ? action('Withdraw publication', 'publication-withdraw', row.id) : '—',
  ]);
  const controls = data.locations.length ? action('Prepare publication', 'publication-new', '', true) : '';
  const history = rows.length
    ? records(['Published', 'Valid until', 'State', 'Action'], rows, 'Recent publications')
    : '<p>No availability updates have been published.</p>';
  return heading('PUBLIC AVAILABILITY', 'Publish approved stock counts', 'Publish a selected storage location under an approved public label. No donor records or bag references are published.', controls)
    + notice(data.locations.length
      ? 'Publish all intended banks together. Each publication replaces the previous one. Stock changes or the first included expiry make it stale. Withdrawing it keeps earlier publications hidden.'
      : 'Register inventory at a storage location before preparing a publication.')
    + `<p>${data.checked_at ? 'Status checked ' + e(timestamp(data.checked_at)) + ' · ' : ''}<button class="text-button" data-command="retry">Refresh status</button> · <a class="text-link" href="/availability" target="_blank" rel="noopener">View public availability</a></p>`
    + wrap(history);
}
export function staff({ data, params }, actorId) {
  return heading('SYSTEM ADMINISTRATION', 'Staff accounts', 'Changing role or active status invalidates prior sessions and revokes donor assignments and clinical grants.', action('Create staff account', 'staff-new', '', true)) + wrap('<form class="filters" data-filter-form="staff">' + input('q', 'Name or email', params.get('q'), 'search', 'maxlength="120"') + '<button class="button secondary">Search</button></form>' + records(['Name', 'Email', 'Role', 'State', 'Manage'], data.data.map(row => [e(row.name), e(row.email), e(row.role), row.active ? 'Active' : 'Inactive', `<div class="ops-actions">${action('Edit account', 'staff-edit', row.id)}${row.active && actorId && actorId !== row.id ? action('Reset password', 'staff-reset', row.id) : ''}</div>`]), 'Staff directory') + pager({ ...data.meta, from: (data.meta.current_page - 1) * 20 + 1 }, params, 'staff', data.data.length));
}
