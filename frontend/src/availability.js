import { request } from './api.js';
import { availabilityView, publicationLifetime } from './public-views.js';
const main = document.querySelector('#publication');
let controller; let timer; let expiryTimer;
let selected = '';
let snapshot;
let rendered = '';
function display(result) {
  snapshot = result;
  const next = availabilityView(result, selected);
  if (next === rendered) return;
  const focused = document.activeElement;
  const restoreFocus = main.contains(focused);
  const wasFilter = focused?.id === 'bank-filter';
  const wasContact = focused?.matches('.facility-contact a');
  main.innerHTML = next;
  const filter = main.querySelector('#bank-filter');
  if (!filter || ![...filter.options].some(option => option.value === selected)) selected = '';
  if (filter) filter.value = selected;
  rendered = next;
  if (restoreFocus) {
    const target = (wasFilter && filter) || (wasContact && main.querySelector('.facility-contact a')) || main.querySelector('#refresh-availability');
    target?.focus({ preventScroll: true });
  }
}
async function refresh() {
  controller?.abort(); controller = new AbortController(); const current = controller;
  clearTimeout(timer); main.setAttribute('aria-busy', 'true');
  try {
    const started = performance.now();
    const result = await request('/api/v1/public/availability', { signal: current.signal });
    if (current.signal.aborted) return;
    clearTimeout(expiryTimer);
    const remaining = publicationLifetime(result, performance.now() - started);
    const expire = () => display({ ...result, state: 'stale', data: [] });
    if (result.state === 'available' && !remaining) expire();
    else display(result);
    if (remaining) expiryTimer = setTimeout(expire, remaining);
  } catch (error) {
    if (current.signal.aborted) return;
    clearTimeout(expiryTimer);
    display({ state: 'error' });
  } finally {
    if (!current.signal.aborted) { main.removeAttribute('aria-busy'); if (!document.hidden) timer = setTimeout(refresh, 60000); }
  }
}
main.addEventListener('change', event => {
  if (event.target.id !== 'bank-filter' || !snapshot) return;
  selected = event.target.value;
  display(snapshot);
});
main.addEventListener('click', event => { if (event.target.closest('#refresh-availability')) refresh(); });
function suspend() {
  controller?.abort();
  clearTimeout(timer);
  clearTimeout(expiryTimer);
  rendered = '';
  snapshot = null;
  main.removeAttribute('aria-busy');
  main.textContent = 'Checking published availability…';
}
document.addEventListener('visibilitychange', () => {
  if (document.hidden) suspend();
  else refresh();
});
window.addEventListener('pagehide', suspend);
window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
refresh();
