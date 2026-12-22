import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { Window } from 'happy-dom';
test('leaving password recovery clears the form and prevents a delayed submit after navigation', async () => {
 const browser = new Window({ url: 'http://127.0.0.1:8000/recovery#token=qa-token&email=qa%40example.test' });
 browser.document.body.innerHTML = '<main id="main" tabindex="-1"></main>';
 for (const key of ['window','document','location','history','HTMLElement','Element','HTMLInputElement','HTMLFormElement','FormData']) globalThis[key] = key === 'window' ? browser : browser[key];
 let finish;
 const calls = [];
 globalThis.fetch = async path => {
   calls.push(path);
   return new Promise(resolve => { finish = resolve; });
 };
 try {
   await import('../src/recovery.js?navigation');
   const main = browser.document.querySelector('main');
   main.querySelectorAll('[type="password"]').forEach(input => { input.value = 'QA-Fictional9!'; });
   main.querySelector('form').requestSubmit();
   assert.match(main.querySelector('[role="status"]').textContent, /Saving/);
   browser.dispatchEvent(new browser.Event('pagehide'));
   assert.equal(main.textContent, '');
   finish(new Response(null, { status: 204 }));
   await new Promise(resolve => setImmediate(resolve));
   assert.deepEqual(calls, ['/sanctum/csrf-cookie']);
   const event = new browser.Event('pageshow');
   Object.defineProperty(event, 'persisted', { value: true });
   browser.dispatchEvent(event);
   assert.match(main.textContent, /Request another reset link/);
   assert.equal(main.querySelector('form'), null);
 } finally { await browser.close(); }
});

test('recovery needs a server confirmation before announcing success', async () => {
  const browser = new Window({ url: 'http://127.0.0.1:8000/recovery#token=qa-token&email=qa%40example.test' });
  browser.document.body.innerHTML = '<main id="main" tabindex="-1"></main>';
  for (const key of ['window','document','location','history','HTMLElement','Element','HTMLInputElement','HTMLFormElement','FormData']) globalThis[key] = key === 'window' ? browser : browser[key];
  let attempts = 0;
  globalThis.fetch = async path => {
    if (path === '/sanctum/csrf-cookie') return new Response(null, { status: 204 });
    attempts++;
    return new Response('{}', { status: 200 });
  };
  try {
    await import('../src/recovery.js?incomplete');
    const form = browser.document.querySelector('form');
    form.querySelectorAll('[type="password"]').forEach(input => { input.value = 'QA-Fictional9!'; });
    form.requestSubmit();
    for (let i = 0; i < 60 && !form.querySelector('.form-error').textContent; i++) await new Promise(resolve => setTimeout(resolve, 5));
    assert.equal(attempts, 1);
    assert.equal(browser.document.querySelector('#recovery-result'), null);
    assert.match(form.querySelector('.form-error').textContent, /not confirmed/);
    assert.equal(form.elements.namedItem('password').value, '');
    assert.equal(form.querySelector('button').disabled, false);
  } finally { await browser.close(); }
});

test('recovery explains disabled mail and submits a token without retaining it in the address bar', async () => {
 const browser=new Window({url:'http://127.0.0.1:8000/recovery'});browser.document.write(await readFile(new URL('../recovery.html',import.meta.url),'utf8'));
 for(const key of ['window','document','location','history','HTMLElement','Element','HTMLInputElement','HTMLFormElement','FormData'])globalThis[key]=key==='window'?browser:browser[key];
 const document=browser.document;const writes=[];
 globalThis.fetch=async(path,options={})=>{if(path==='/sanctum/csrf-cookie')return new Response(null,{status:204});if(options.method==='POST'){writes.push(JSON.parse(options.body));return new Response(JSON.stringify({message:'Password updated. Sign in with your new password.'}),{status:200})}return new Response(JSON.stringify({email_recovery_enabled:false}),{status:200})};
 const wait=async fn=>{for(let i=0;i<100;i++){if(fn())return;await new Promise(r=>setTimeout(r,5))}assert.ok(fn())};
 await import('../src/recovery.js?disabled');await wait(()=>document.querySelector('#main').textContent.includes('not configured'));assert.equal(document.querySelector('form'),null);assert.equal(writes.length,0);
 const originalFetch = globalThis.fetch;
 const recoveryStatusReads = [];
 globalThis.fetch = async (path, options) => {
   if (path === '/api/v1/auth/recovery') {
     recoveryStatusReads.push(path);
     return new Response(null, { status: 503 });
   }
   return originalFetch(path, options);
 };
 browser.document.body.innerHTML='<main id="main" tabindex="-1"></main>';browser.location.hash='#token=fictional-token&email=qa%40example.test';await import('../src/recovery.js?token');await wait(()=>document.querySelector('.recovery-form'));
 assert.equal(recoveryStatusReads.length, 0);
 document.querySelector('[name="password"]').value = 'Fictional-Password9!';
 document.querySelector('[name="password_confirmation"]').value = 'Other-Password9!';
 document.querySelector('form').requestSubmit();
 assert.equal(document.activeElement, document.querySelector('[name="password_confirmation"]'));
 assert.equal(writes.length, 0);
 assert.equal(browser.location.hash,'');document.querySelector('[name="password"]').value='Fictional-Password9!';document.querySelector('[name="password_confirmation"]').value='Fictional-Password9!';document.querySelector('form').requestSubmit();await wait(()=>document.querySelector('#recovery-result'));
 assert.equal(writes.at(-1).token,'fictional-token');assert.equal(document.querySelector('[type="password"]'),null);await browser.close();
});
