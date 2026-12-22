import { api, request } from './api.js';
import { input } from './operations-views.js';
import { resetErrors, showFieldErrors } from './workspace-forms.js';

const main = document.querySelector('#main');
const change = location.hash === '#change';
const reset = new URLSearchParams(location.hash.slice(1));
const hasLink = reset.has('token');
if (hasLink) history.replaceState(null, '', location.pathname);
const back = '<p><a href="/workspace">Return to staff workspace</a></p>';
const restart = '<p><a href="/recovery">Request another reset link</a></p>';
let generation = 0;

function showForm() {
  const settingPassword = change || hasLink;
  const title = change ? 'Change your password' : hasLink ? 'Choose a new password' : 'Recover your account';
  const help = settingPassword
    ? 'Use 12 to 128 characters with uppercase and lowercase letters, a number and a symbol.'
    : 'Enter your staff email address to request a password reset.';
  const identity = change
    ? input('current_password', 'Current password', '', 'password', 'required autocomplete="current-password"')
    : input('email', 'Staff email address', reset.get('email') || '', 'email', 'required maxlength="255" autocomplete="email"');
  const passwords = settingPassword
    ? input('password', 'New password', '', 'password', 'required minlength="12" maxlength="128" autocomplete="new-password"')
      + input('password_confirmation', 'Confirm new password', '', 'password', 'required minlength="12" maxlength="128" autocomplete="new-password"')
    : '';
  main.innerHTML = `<h1>${title}</h1><p>${help}</p>
    <form class="recovery-form">${identity}${passwords}
      <p class="form-error" role="alert" tabindex="-1"></p>
      <button class="button primary">${settingPassword ? 'Save password' : 'Request reset email'}</button>
      <span role="status"></span>
    </form>${hasLink ? restart : ''}${back}`;
}

async function start() {
  const current = ++generation;
  main.innerHTML = '<p role="status">Checking account recovery…</p>';
  if (hasLink && !reset.get('token')) {
    main.innerHTML = '<h1>Incomplete reset link</h1>' + restart + back;
    return;
  }
  try {
    const status = hasLink || change ? null : await request('/api/v1/auth/recovery');
    if (change) await api.me();
    if (current !== generation) return;
    if (!hasLink && !change && status?.email_recovery_enabled !== true) {
      main.innerHTML = '<h1>Recover your account</h1><p class="notice">Email recovery is not configured. Contact your System Administrator for assistance. No email has been sent.</p>' + back;
      return;
    }
    showForm();
  } catch {
    if (current !== generation) return;
    main.innerHTML = '<h1>Account recovery unavailable</h1><p>Sign in before changing your password, or retry when connected.</p><button class="button secondary" id="retry-recovery">Try again</button>' + back;
  }
}

main.addEventListener('click', event => { if (event.target.closest('#retry-recovery')) start(); });
main.addEventListener('submit', async event => {
  event.preventDefault();
  const form = event.target;
  const button = form.querySelector('button');
  if (button.disabled || !form.reportValidity()) return;
  resetErrors(form);
  const confirmation = form.elements.namedItem('password_confirmation');
  if (confirmation && confirmation.value !== form.elements.namedItem('password').value) {
    showFieldErrors(form, { password_confirmation: ['Enter the same password in both fields.'] });
    return;
  }
  button.disabled = true;
  button.setAttribute('aria-busy', 'true');
  const status = form.querySelector('[role="status"]');
  status.textContent = change || hasLink ? 'Saving your password…' : 'Requesting a reset link…';
  const region = form.querySelector('.form-error');
  try {
    const body = Object.fromEntries(new FormData(form));
    if (hasLink) body.token = reset.get('token');
    await api.csrf();
    if (!form.isConnected) return;
    const endpoint = change ? 'password' : hasLink ? 'reset-password' : 'forgot-password';
    const result = await request('/api/v1/auth/' + endpoint, { method: 'POST', body });
    if (!form.isConnected) return;
    if (typeof result?.message !== 'string' || !result.message.trim()) {
      throw new Error('The request was not confirmed. Check your account before trying again.');
    }
    reset.delete('token');
    reset.delete('email');
    form.reset();
    main.innerHTML = '<h1>' + (change || hasLink ? 'Password updated' : 'Request received') + '</h1><p role="status" id="recovery-result"></p>' + back;
    main.querySelector('#recovery-result').textContent = result.message;
    main.focus();
  } catch (error) {
    if (!form.isConnected) return;
    region.textContent = error.status === 503 ? 'Email recovery is unavailable. Contact your administrator.' : error.message || 'The request could not complete.';
    form.querySelectorAll('[type="password"]').forEach(field => { field.value = ''; });
    if (!showFieldErrors(form, error.errors ?? {})) {
      region.textContent += ' ' + Object.values(error.errors || {}).flat().join(' ');
      region.focus();
    }
  } finally {
    status.textContent = '';
    button.disabled = false;
    button.removeAttribute('aria-busy');
  }
});

window.addEventListener('pagehide', () => {
  generation++;
  reset.delete('token');
  reset.delete('email');
  main.replaceChildren();
});
window.addEventListener('pageshow', event => {
  if (event.persisted) start();
});
start();
