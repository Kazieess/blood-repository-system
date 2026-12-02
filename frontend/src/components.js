import { escapeHtml as e, icon } from './ui.js';

export function heading(eyebrow, title, description, controls = '') {
  return `<section class="page-heading"><div><p class="eyebrow">${e(eyebrow)}</p><h1>${e(title)}</h1><p>${e(description)}</p></div><div class="heading-actions">${controls}</div></section>`;
}

export function table(headers, rows, caption) {
  if (!rows.length) return `<div class="empty-state">${icon('search')}<h2>No matching records</h2><p>Try a different search or clear the filters.</p></div>`;
  return `<div class="table-scroll" tabindex="0" role="region" aria-label="${e(caption)}"><table><caption class="sr-only">${e(caption)}</caption><thead><tr>${headers.map(header => `<th scope="col">${e(header)}</th>`).join('')}</tr></thead><tbody>${rows.map(row => `<tr>${row.map(cell => `<td>${cell}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
}
