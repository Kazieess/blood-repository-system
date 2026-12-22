import { api, ApiError } from './api.js';
import { escapeHtml as e, icon, initials } from './ui.js';
import * as view from './workspace-ui.js';
import * as editor from './workspace-forms.js';
import { WorkspaceOperations, toInstant } from './workspace-operations.js';
import { labels as operationLabels } from './operations-views.js';

const main = document.querySelector('#main');
const dialog = document.querySelector('#record-dialog');
if (!(main instanceof HTMLElement) || !(dialog instanceof HTMLDialogElement)) throw new Error('Workspace elements are missing.');
let user = null; let currentDonor = null; let editingDonor = null; let latestConflict = null;
let pendingKey = null; let initialValues = ''; let loadController; let generation = 0; let lastTrigger;
let registryQuery = '';
let sessionVersion = 0;
let sessionChannel;
let loadedAudit = []; let toastTimer; let renderedHash = ''; let loginBusy = false;
const trail = [];
function updateBackLink(section) {
  const link = document.querySelector('#workspace-back');
  if (!user || ['login', 'access'].includes(section)) {
    trail.length = 0;
    link.hidden = true;
    link.removeAttribute('href');
    return;
  }
  const current = location.hash || '#/overview';
  if (trail.at(-2) === current) trail.pop();
  else if (trail.at(-1) !== current) trail.push(current);
  if (trail.length > 80) trail.shift();
  link.hidden = trail.length < 2 && section === 'overview';
  link.href = trail.at(-2) || '#/overview';
}
const sectionLabels = { overview: 'Overview', donors: 'Donor registry', audit: 'Audit trail', guide: 'Workspace guide', ...operationLabels };
const allowed = permission => view.has(user, permission);
const operations = new WorkspaceOperations({ user: () => user, dialog, toast, navigate, refresh: () => render(), expired: () => clearSession('Your session ended. Sign in again to continue.'), remember: trigger => { lastTrigger = trigger; } });
function route() {
  const [path, query = ''] = (location.hash.slice(1) || '/overview').split('?');
  const parts = path.split('/').filter(Boolean);
  return { section: parts[0] || 'overview', id: parts[1] || '', parts, params: new URLSearchParams(query) };
}
function navigate(path) { const target = '#/' + path; if (location.hash === target) render(); else location.hash = target; }
function toast(message) {
  const region = document.querySelector('#toast');
  document.querySelector('#toast-message').textContent = message; region.hidden = false;
  clearTimeout(toastTimer); toastTimer = setTimeout(() => { if (region.isConnected) region.hidden = true; }, 8000);
}
function errorText(error) { return error instanceof ApiError ? error.message + (error.requestId ? ` Reference: ${error.requestId}` : '') : 'The request could not be completed. Try again.'; }
function hydrate() { document.querySelectorAll('[data-icon]').forEach(item => { item.innerHTML = icon(item.dataset.icon); }); }
const sectionPicker = document.querySelector('#workspace-section');
sectionPicker.addEventListener('change', () => {
  if (sectionPicker.value) navigate(sectionPicker.value);
});
function updatePicker(section) {
  sectionPicker.replaceChildren();
  if (!user) return;
  for (const link of document.querySelectorAll('.sidebar nav a[data-section]')) {
    if (link.hidden) continue;
    const option = document.createElement('option');
    option.value = link.dataset.section;
    option.textContent = link.textContent.trim();
    sectionPicker.append(option);
  }
  if (![...sectionPicker.options].some(option => option.value === section)) {
    const current = document.createElement('option');
    current.value = '';
    current.textContent = sectionLabels[section] || 'Choose a section';
    sectionPicker.prepend(current);
    sectionPicker.value = '';
  } else sectionPicker.value = section;
}
function updateShell(section) {
  document.body.classList.toggle('public-view', !user);
  updateBackLink(section);
  document.querySelector('#account-label').textContent = user?.name ?? 'Account';
  document.querySelector('#account-initials').textContent = initials(user?.name ?? 'Staff account');
  document.querySelector('#workspace-title').textContent = sectionLabels[section] ?? 'Workspace';
  document.querySelector('.sidebar .brand').href = '#/overview';
  document.querySelectorAll('[data-feature]').forEach(link => { link.hidden = !allowed(link.dataset.feature); });
  document.querySelectorAll('[data-section]').forEach(link => { if (link.dataset.section === section) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current'); });
  updatePicker(section);
  hydrate();
  operations.watchAlerts();
}
function busy(form) { return Boolean(form?.querySelector('[aria-busy="true"]')); }
function isDirty() { const form = dialog.querySelector('#server-donor'); return Boolean(form && JSON.stringify(editor.formValues(form)) !== initialValues) || operations.isDirty(); }
function resetEditor() { editingDonor = null; latestConflict = null; pendingKey = null; initialValues = ''; }
function clearSession(message) {
  sessionVersion++;
  loginBusy = false;
  clearTimeout(toastTimer);
  document.querySelector('#toast').hidden = true;
  document.querySelector('#toast-message').textContent = '';
  user = null; currentDonor = null; loadedAudit = []; generation += 1; loadController?.abort();
  operations.clear();
  resetEditor(); lastTrigger = null; dialog.close(); dialog.innerHTML = ''; render(false); if (message) toast(message);
}
function listenForSessionChanges() {
  if (!window.BroadcastChannel || sessionChannel) return;
  sessionChannel = new window.BroadcastChannel('blood-repository-session');
  sessionChannel.onmessage = event => {
    if (event.data !== 'signed-out' && event.data !== 'signed-in') return;
    if (!user && event.data === 'signed-in' && main.querySelector('#server-login')) return;
    clearSession('Your session changed in another tab. Sign in again to continue.');
    if (location.hash !== '#/login') location.replace('#/login');
  };
}
async function checkSession() {
  const version = sessionVersion;
  try {
    const result = await api.me();
    if (version !== sessionVersion) return;
    user = result.data;
    await render(false);
  } catch (error) {
    if (version !== sessionVersion) return;
    clearSession(error.status === 401 ? '' : errorText(error));
  }
}
function focusPage() {
  main.focus({ preventScroll: true });
  window.scrollTo({ top: 0, left: 0, behavior: 'instant' });
}

async function render(focus = true) {
  operations.clear();
  const requestId = ++generation; loadController?.abort(); loadController = new AbortController();
  const current = route(); currentDonor = null; loadedAudit = []; renderedHash = location.hash;
  if (!user || !['donors', 'donations', 'clinical', 'trace', 'assignments'].includes(current.section)) registryQuery = '';
  updateShell(current.section);
  if (!user) {
    main.removeAttribute('aria-busy');
    main.innerHTML = view.loginView(); document.title = 'Staff sign-in | Blood Repository';
    if (focus) main.querySelector('input')?.focus(); return;
  }
  main.setAttribute('aria-busy', 'true'); main.innerHTML = view.loading();
  try {
    let html;
    if (current.parts.length > 2 || current.id && !['donors', 'donations', 'inventory', 'assignments', 'clinical', 'trace'].includes(current.section) || ['donations', 'clinical', 'trace'].includes(current.section) && !current.id) throw new ApiError('This page does not exist.', 404);
    if (current.section === 'login' || current.section === 'access') { navigate('overview'); return; }
    if (current.section === 'overview') {
      const [donors, activity] = await Promise.all([
        allowed('donors.read') ? api.donors(new URLSearchParams({ overview: '1' }), loadController.signal) : null,
        allowed('audit.read') ? api.audit(new URLSearchParams({ per_page: '5' }), loadController.signal) : null,
      ]);
      if (requestId !== generation) return;
      loadedAudit = activity?.data ?? []; html = view.overview(user, donors, activity);
    } else if (current.section === 'donors') {
      if (!allowed('donors.read')) throw new ApiError('Your account cannot access donor records.', 403);
      if (current.id) {
        const result = await api.donor(current.id, loadController.signal); if (requestId !== generation) return;
        currentDonor = result.data; html = view.profile(currentDonor, operations.profileLinks(currentDonor), registryQuery);
      } else {
        const result = await api.donors(current.params, loadController.signal);
        if (requestId !== generation) return;
        registryQuery = current.params.toString();
        html = view.registry(user, result, current.params);
      }
    } else if (current.section === 'audit') {
      if (!allowed('audit.read')) throw new ApiError('Your account cannot access the audit trail.', 403);
      const result = await api.audit(current.params, loadController.signal); if (requestId !== generation) return;
      loadedAudit = result.data; html = view.auditView(result, current.params);
    } else if (current.section === 'guide') html = view.guide(user) + operations.links();
    else if (operations.supports(current.section)) html = await operations.render(current.section, current.id, current.params, loadController.signal);
    else throw new ApiError('This page does not exist.', 404);
    if (requestId !== generation) return;
    main.innerHTML = html; document.title = `${currentDonor ? 'Donor profile' : sectionLabels[current.section] ?? 'Workspace'} | Blood Repository`;
    if (focus) focusPage();
  } catch (error) {
    if (requestId !== generation || error?.name === 'AbortError') return;
    if (error.status === 401 || error.status === 419) { clearSession('Your session ended. Sign in again to continue.'); return; }
    if (error.status === 422 && current.params.size) {
      const path = current.parts.map(encodeURIComponent).join('/');
      main.innerHTML = `<section class="panel empty-state" role="alert"><h1>Check the filters</h1>
        <p>One or more filter values could not be applied.</p>
        <a class="button secondary" href="#/${e(path)}">Clear filters</a></section>`;
      if (focus) focusPage();
      return;
    }
    main.innerHTML = view.failure(error instanceof ApiError ? error : new ApiError('The workspace could not read the server response. Try again.', 0)); if (focus) focusPage();
  } finally { if (requestId === generation) main.removeAttribute('aria-busy'); }
}
function openRecord(edit, trigger) {
  if (edit && !currentDonor?.can_update || !edit && !allowed('donors.create')) { toast('Your account cannot make this change.'); return; }
  lastTrigger = trigger; editingDonor = edit ? { ...currentDonor } : null; latestConflict = null;
  pendingKey = crypto.randomUUID(); dialog.innerHTML = editor.donorForm(editingDonor);
  initialValues = JSON.stringify(editor.formValues(dialog.querySelector('form'))); dialog.showModal();
}
function closeRequested() {
  if (dialog.querySelector('.operation-form') || operations.isDirty()) { operations.requestClose(); return; }
  const form = dialog.querySelector('#server-donor'); if (busy(dialog)) return;
  if (isDirty()) {
    const panel = form.querySelector('#discard-panel'); panel.hidden = false;
    panel.querySelector('[data-command="keep-editing"]').focus(); return;
  }
  dialog.close();
}
let checkingSession = false;
async function verifyReturningSession() {
  if (!user || document.hidden || checkingSession || navigator.onLine === false) return;
  const version = sessionVersion;
  checkingSession = true;
  try {
    const result = await api.me();
    if (version !== sessionVersion) return;
    if (result?.data?.id !== user.id) clearSession('Your account changed. Sign in again to continue.');
  } catch (error) {
    if (version !== sessionVersion) return;
    if ([401, 419].includes(error.status)) clearSession('Your session ended. Sign in again to continue.');
    else toast('Could not verify the session. Check your connection before saving.');
  } finally {
    checkingSession = false;
  }
}
document.addEventListener('visibilitychange', verifyReturningSession);
window.addEventListener('online', verifyReturningSession);

async function refreshSession() {
  const version = sessionVersion;
  const requestId = generation;
  const accountDialog = dialog.querySelector('[data-command="refresh-session"]');
  try {
    const result = await api.me();
    if (version !== sessionVersion || requestId !== generation || (dialog.open && !accountDialog?.isConnected)) return;
    if (result?.data?.id !== user.id) { clearSession('Your account changed. Sign in again to continue.'); return; }
    user = result.data; dialog.close(); await render();
    if (version === sessionVersion) toast('Your account access has been refreshed.');
  } catch (error) {
    if (version !== sessionVersion) return;
    if (error.status === 401 || error.status === 419) clearSession('Your session ended. Sign in again.');
    else toast(errorText(error));
  }
}
async function loadLatest(trigger) {
  const form = dialog.querySelector('#server-donor'); if (!form?.dataset.id || busy(dialog)) return;
  trigger.disabled = true; trigger.setAttribute('aria-busy', 'true');
  try {
    const result = await api.donor(form.dataset.id);
    if (!form.isConnected) return;
    latestConflict = result.data;
    if (!latestConflict.can_update) { clearSession('Your access changed. Sign in again before continuing.'); return; }
    editor.showComparison(form, latestConflict, editor.formValues(form));
  } catch (error) {
    if (form.isConnected) handleDonorError(error, form);
  }
  finally { trigger.disabled = false; trigger.removeAttribute('aria-busy'); }
}
function applyLatest() {
  const form = dialog.querySelector('#server-donor'); if (!form || !latestConflict) return;
  const draft = editor.formValues(form);
  for (const [key] of editor.donorFields) form.elements.namedItem(key).value = form.elements.namedItem('resolve_' + key).value === 'draft' ? draft[key] : latestConflict[key];
  form.elements.namedItem('version').value = latestConflict.version; editingDonor = { ...latestConflict }; latestConflict = null;
  editor.resetErrors(form); editor.showDetails(form);
  form.querySelector('.workspace-form-status').textContent = 'Comparison choices applied. Review the entries and reason before saving.';
}
async function command(trigger) {
  if (busy(dialog) && ['close', 'discard', 'back-to-details', 'load-conflict', 'apply-conflict', 'keep-editing', 'logout'].includes(trigger.dataset.command)) return;
  switch (trigger.dataset.command) {
    case 'create': openRecord(false, trigger); break;
    case 'edit': openRecord(true, trigger); break;
    case 'close': closeRequested(); break;
    case 'discard': dialog.close(); break;
    case 'keep-editing': {
      dialog.querySelector('#discard-panel').hidden = true;
      const stage = dialog.querySelector('#server-donor').dataset.stage;
      dialog.querySelector(stage === 'review' ? '#review-heading' : stage === 'conflict' ? '#conflict-heading' : '[name="name"]')?.focus();
      break;
    }
    case 'back-to-details': editor.showDetails(dialog.querySelector('form')); break;
    case 'load-conflict': await loadLatest(trigger); break;
    case 'apply-conflict': applyLatest(); break;
    case 'retry': await render(); break;
    case 'refresh-session': await refreshSession(); break;
    case 'dismiss-toast': document.querySelector('#toast').hidden = true; break;
    case 'toggle-password': {
      const field = document.querySelector('#staff-password'); const show = field.type === 'password'; field.type = show ? 'text' : 'password';
      trigger.textContent = show ? 'Hide' : 'Show'; trigger.setAttribute('aria-pressed', String(show)); break;
    }
    case 'copy-reference':
      try { if (!navigator.clipboard || !currentDonor) throw new Error('Clipboard unavailable'); await navigator.clipboard.writeText(currentDonor.id); toast('Donor reference copied.'); }
      catch { toast('Could not copy automatically. Select the displayed reference to copy it.'); } break;
    case 'account': lastTrigger = trigger; dialog.innerHTML = view.accountDetails(user); dialog.showModal(); break;
    case 'audit-details': {
      const item = loadedAudit.find(record => String(record.id) === trigger.dataset.id);
      if (item) { lastTrigger = trigger; dialog.innerHTML = view.auditDetails(item); dialog.showModal(); } break;
    }
    case 'logout':
      if (busy(dialog)) return; trigger.disabled = true;
      try {
        await api.logout();
        sessionChannel?.postMessage('signed-out');
        clearSession('Signed out.'); location.replace('#/login');
      }
      catch (error) { if (error.status === 401 || error.status === 419) clearSession('Your session has ended.'); else toast(errorText(error)); }
      finally { trigger.disabled = false; } break;
  }
}
async function submitLogin(form) {
  const version = sessionVersion;
  if (loginBusy) return; loginBusy = true; const button = form.querySelector('[type="submit"]'); button.disabled = true; button.setAttribute('aria-busy', 'true');
  const region = form.querySelector('.form-error'); editor.resetErrors(form);
  try {
    const values = Object.fromEntries(new FormData(form)); const result = await api.login(values.email, values.password);
    if (version !== sessionVersion) return;
    user = result.data; form.reset();
    sessionChannel?.postMessage('signed-in');
    const target = route(); if (!location.hash || target.section === 'login' || target.section === 'access') navigate('overview'); else await render();
  } catch (error) {
    if (error.status === 422 || error.status === 401) region.textContent = 'Wrong email address or password.';
    else region.textContent = errorText(error);
    form.elements.namedItem('password').value = ''; region.tabIndex = -1; region.focus();
  } finally { if (version === sessionVersion) loginBusy = false; button.disabled = false; button.removeAttribute('aria-busy'); }
}
function handleDonorError(error, form) {
  if ([401, 419].includes(error.status)) {
    clearSession('Your session expired. Sign in again before saving.');
  } else if ([403, 404].includes(error.status)) {
    dialog.close();
    resetEditor();
    dialog.innerHTML = '';
    render();
    toast('Access changed. Check the latest record before continuing.');
  } else {
    form.querySelector('.form-error').textContent = errorText(error);
  }
}
async function checkRegistration(form, values) {
  const button = form.querySelector('[type="submit"]');
  const notice = document.createElement('p');
  notice.className = 'notice';
  notice.setAttribute('role', 'status');
  notice.textContent = 'Checking assigned records for a possible match…';
  form.querySelector('#save-review').prepend(notice);
  button.disabled = true;
  button.setAttribute('aria-busy', 'true');
  try {
    const result = await api.matchDonor(values);
    if (!notice.isConnected) return;
    if (typeof result?.possible_match !== 'boolean') throw new ApiError('Check unavailable.', 0);
    if (result.possible_match) {
      notice.textContent = 'Possible duplicate. An assigned record has the same name and municipality. Check the registry before registering another person.';
      button.textContent = 'Register separate donor';
    } else notice.remove();
  } catch (error) {
    if (!notice.isConnected) return;
    if ([401, 403, 404, 419].includes(error.status)) handleDonorError(error, form);
    else notice.textContent = 'Could not check for duplicates. Search the registry before registering another donor.';
  } finally {
    button.disabled = false;
    button.removeAttribute('aria-busy');
  }
}

async function submitDonor(form) {
  if (busy(form) || form.dataset.stage === 'conflict' || !form.querySelector('#discard-panel').hidden) return;
  if (editor.reviewChanged(form, () => editor.showDetails(form))) return;
  editor.resetErrors(form); const values = editor.formValues(form); const errors = editor.validateFields(form, values);
  if (Object.keys(errors).length) { editor.showDetails(form); editor.showFieldErrors(form, errors); return; }
  if (form.dataset.stage === 'details') {
    editor.showReview(form, values, editingDonor);
    if (!editingDonor) await checkRegistration(form, values);
    return;
  }
  const confirmLabel = form.querySelector('[type="submit"]').textContent;
  const button = form.querySelector('[type="submit"]'); button.disabled = true; button.setAttribute('aria-busy', 'true'); button.textContent = 'Saving…';
  try {
    form.querySelector('.workspace-form-status').textContent = 'Saving donor record…';
    const result = form.dataset.id ? await api.updateDonor(form.dataset.id, values) : await api.createDonor(values, pendingKey);
    if (!form.isConnected) return;
    const saved = result?.data;
    const validId = typeof saved?.id === 'string' && /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i.test(saved.id);
    if (!validId || !Number.isSafeInteger(saved.version) || saved.version < 1
        || (form.dataset.id && (saved.id !== form.dataset.id || saved.version !== values.version + 1))) {
      throw new ApiError('The server did not confirm the expected donor record.', 0);
    }
    resetEditor(); dialog.close(); navigate(`donors/${encodeURIComponent(result.data.id)}`); toast('Saved to the database.');
  } catch (error) {
    if (!form.isConnected) return;
    handleDonorError(error, form);
    if (!form.isConnected) return;
    const region = form.querySelector('.form-error');
    if (error.status === 409 && form.dataset.id) editor.showConflict(form);
    else if (error.status === 409) { region.textContent += ' This registration reference was already used. Check the registry before starting another registration.'; region.focus(); }
    else if (error.status === 422) { editor.showDetails(form); if (!editor.showFieldErrors(form, error.errors ?? {})) region.focus(); }
    else {
      if (error.status === 0 || error.status >= 500) {
        region.textContent += form.dataset.id
          ? ' The correction was not confirmed. Check the saved record before making another change.'
          : ' The save could not be confirmed. Retry this unchanged entry to avoid creating a duplicate.';
      }
      region.focus();
    }
  } finally {
    form.querySelector('.workspace-form-status').textContent = '';
    button.disabled = false;
    button.removeAttribute('aria-busy');
    if (form.dataset.stage === 'review') button.textContent = confirmLabel;
  }
}
// The review and confirmation stages share a button. A double-click must stop at review.
dialog.addEventListener('click', event => {
  if (event.detail > 1 && event.target.closest('form[data-stage="review"] button[type="submit"]')) {
    event.preventDefault();
  }
});
document.addEventListener('click', event => {
  if (event.target.closest?.('.skip-link[href="#main"]')) {
    event.preventDefault();
    main.focus();
    return;
  }
  const reset = event.target.closest?.('form[data-filter-form] a[href]');
  if (reset && reset.hash === location.hash && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
    event.preventDefault();
    render();
    return;
  }
  if (!(event.target instanceof Element)) return; const trigger = event.target.closest('[data-command]'); if (!(trigger instanceof HTMLElement)) return;
  command(trigger).catch(error => toast(errorText(error)));
});
function validateDateRange(form) {
  const from = form.elements.namedItem('from');
  const to = form.elements.namedItem('to');
  if (!from || !to) return true;
  const invalid = from.value && to.value && from.value > to.value;
  const message = form.querySelector('[data-error="to"]');
  if (invalid) {
    message.textContent = 'Choose an end date on or after the start date.';
    message.id = 'filter-date-error';
    to.setAttribute('aria-invalid', 'true');
    to.setAttribute('aria-describedby', message.id);
    to.focus();
    return false;
  }
  message.textContent = '';
  to.removeAttribute('aria-invalid');
  to.removeAttribute('aria-describedby');
  return true;
}

document.addEventListener('input', event => {
  const form = event.target.form;
  if (form?.dataset.filterForm && form.querySelector('#filter-date-error') && ['from', 'to'].includes(event.target.name)) {
    const to = form.elements.namedItem('to');
    if (!to.value || form.elements.namedItem('from').value <= to.value) validateDateRange(form);
  }
});
document.addEventListener('submit', event => {
  const form = event.target; if (!(form instanceof HTMLFormElement)) return; event.preventDefault(); if (!form.reportValidity()) return;
  if (form.matches('.operation-form')) return;
  if (form.dataset.filterForm) {
    if (!validateDateRange(form)) return;
    const query = new URLSearchParams([...new FormData(form)].filter(([, value]) => String(value).trim()));
    if (form.dataset.filterForm === 'inventory' && query.get('expires_before')) query.set('expires_before', toInstant(query.get('expires_before')));
    navigate(`${form.dataset.filterForm}?${query}`); return;
  }
  const operation = form.id === 'server-login' ? submitLogin(form) : form.id === 'server-donor' ? submitDonor(form) : null;
  operation?.catch(error => toast(errorText(error)));
});
dialog.addEventListener('cancel', event => { if (busy(dialog) || isDirty()) { event.preventDefault(); closeRequested(); } });
dialog.addEventListener('close', () => {
  if (dialog.open) return;
  operations.closed();
  resetEditor(); dialog.innerHTML = ''; if (lastTrigger?.isConnected) lastTrigger.focus(); lastTrigger = null;
  if (user && location.hash !== renderedHash) render();
});
window.addEventListener('hashchange', () => {
  if (!dialog.open && location.hash !== renderedHash) render();
});
window.addEventListener('beforeunload', event => { if (isDirty() || busy(dialog)) { event.preventDefault(); event.returnValue = ''; } });
function networkStatus() {
  const region = document.querySelector('#connection-notice'); region.hidden = navigator.onLine !== false;
  region.textContent = 'You appear to be offline. Unsaved entries stay in this tab; no save is confirmed until the server responds.';
}
window.addEventListener('offline', networkStatus);
window.addEventListener('online', () => { networkStatus(); toast('Connection restored. Retry or refresh the current view when ready.'); });
window.addEventListener('pagehide', () => {
  sessionChannel?.close();
  sessionChannel = null;
  clearSession();
  main.replaceChildren();
});
window.addEventListener('pageshow', event => {
  if (!event.persisted) return;
  listenForSessionChanges();
  checkSession();
});
networkStatus(); hydrate(); listenForSessionChanges();
await checkSession();
