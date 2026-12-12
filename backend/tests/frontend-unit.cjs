'use strict';
// Offline scheduling regressions. No browser, environment file, network or database.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = (name) => fs.readFileSync(path.join(__dirname, '../..', name), 'utf8');
let checks = 0;
function expect(value, label) { assert.ok(value, label); checks++; }
const deferred = () => { let resolve, reject; const promise = new Promise((yes, no) => { resolve = yes; reject = no; }); return { promise, resolve, reject }; };
const settle = () => new Promise((resolve) => setImmediate(resolve));
class Element extends EventTarget {
  constructor() { super(); this.dataset = {}; this.hidden = false; this.isConnected = true; this.classList = { toggle() {}, add() {} };
    this.children = []; }
  setAttribute(name, value) { this[name] = value; }
  removeAttribute(name) { delete this[name]; }
  append(...items) { this.children.push(...items); }
  prepend() {}
  replaceChildren(...items) { this.children = items; }
  focus() {}
}
function environment() {
  const elements = new Map();
  const document = new EventTarget();
  Object.assign(document, { readyState: 'complete', visibilityState: 'visible', focused: true, body: new Element(), activeElement: null,
    getElementById: (id) => { if (!elements.has(id)) elements.set(id, new Element()); return elements.get(id); },
    createElement: () => new Element(), createElementNS: () => new Element(), createTextNode: (text) => text,
    hasFocus: () => document.focused });
  const window = new EventTarget();
  Object.assign(window, { location: { pathname: '/pages/products.html', reloads: 0, replacements: [],
    reload() { this.reloads++; }, replace(url) { this.replacements.push(url); } },
    matchMedia: () => Object.assign(new EventTarget(), { matches: false }) });
  const context = vm.createContext({ window, document, location: window.location, Event, URLSearchParams, Intl, Date, setTimeout,
    BroadcastChannel: class { postMessage() {} }, sessionStorage: { removeItem() {} } });
  return { window, document, context };
}
function client() {
  const env = environment(), calls = [];
  env.window.fetch = (url, options) => { const response = deferred(); calls.push({ url, options, ...response }); return response.promise; };
  vm.runInContext(source('js/api.js'), env.context);
  return { ...env, calls, api: env.window.VoltixAPI };
}
const response = (data, status = 200) => ({ ok: status >= 200 && status < 300, status, headers: new Headers(),
  text: async () => JSON.stringify({ success: true, data }) });

async function reads() {
  const { api, calls } = client();
  const first = api.get('/api/products', { page: 1 }), second = api.get('/api/products', { page: 1 });
  expect(calls.length === 1, 'identical pending GETs use one network request');
  calls[0].resolve(response({ items: [], total: 0 })); await Promise.all([first, second]);
  const fresh = api.get('/api/products', { page: 1 });
  expect(calls.length === 2, 'settled business data is never cached');
  calls[1].resolve(response({ items: [], total: 0 })); await fresh;
  const distinct = [api.get('/api/products', { page: 1 }), api.get('/api/products', { page: 2 }),
    api.request('/api/products', { auth: false }), api.request('/api/products', { metadata: true }),
    api.request('/api/products', { signal: new AbortController().signal }),
    api.request('/api/products', { signal: new AbortController().signal })];
  expect(calls.length === 8, 'query, auth, metadata and independently cancellable reads stay separate');
  for (const call of calls.slice(2)) call.resolve(response({ items: [], total: 0 }));
  await Promise.all(distinct);
  const failed = api.get('/api/categories').catch((error) => error);
  calls[8].reject(new TypeError('Offline fixture')); await failed;
  const retry = api.get('/api/categories');
  expect(calls.length === 10, 'a failed read can be retried without a retained rejected promise');
  calls[9].resolve(response({ items: [], total: 0 })); await retry;
}
async function mutations() {
  const { api, calls } = client();
  const old = api.get('/api/products');
  const write = api.post('/api/products', { name: 'Fixture' }, { protect: false });
  const during = api.get('/api/products');
  expect(calls.length === 3, 'a mutation invalidates pending read sharing');
  calls[1].resolve(response({ saved: true })); await write;
  const fresh = api.get('/api/products');
  expect(calls.length === 4, 'post-write refresh starts a new read even if an older read is pending');
  calls[0].resolve(response({ version: 'old' })); await old;
  calls[2].resolve(response({ version: 'during' })); await during;
  const joined = api.get('/api/products');
  expect(calls.length === 4, 'completion of an old read does not remove a newer pending read');
  calls[3].resolve(response({ version: 'fresh' })); await Promise.all([fresh, joined]);
  const writes = [api.post('/api/products', {}, { protect: false }), api.post('/api/products', {}, { protect: false })];
  expect(calls.length === 6, 'writes are never deduplicated or retried');
  calls[4].resolve(response({ saved: true })); calls[5].resolve(response({ saved: true })); await Promise.all(writes);
}
async function security() {
  const { api, calls, window } = client();
  const writes = [api.post('/api/one', {}), api.post('/api/two', {})];
  expect(calls.length === 1 && calls[0].url === '/api/auth/csrf', 'concurrent writes share CSRF acquisition only');
  calls[0].resolve(response({ csrf_token: 'a'.repeat(64) })); await settle();
  expect(calls.length === 3 && calls.slice(1).every((call) => call.options.headers['X-CSRF-Token'] === 'a'.repeat(64)), 'each write receives the CSRF token');
  calls[1].resolve(response({ csrf_token: 'b'.repeat(64) })); calls[2].resolve(response({ saved: true })); await Promise.all(writes);
  const next = api.post('/api/three', {});
  expect(calls[3].options.headers['X-CSRF-Token'] === 'b'.repeat(64), 'rotated CSRF tokens are used on the next write');
  calls[3].resolve(response({ saved: true })); await next;
  let expired = 0; window.addEventListener('voltix:session-expired', () => expired++);
  const denied = [api.get('/api/products').catch((error) => error), api.get('/api/products').catch((error) => error)];
  calls[4].resolve({ ok: false, status: 401, headers: new Headers(), text: async () => JSON.stringify({ success: false,
    error: { code: 'UNAUTHENTICATED', message: 'Sign in.' } }) });
  const errors = await Promise.all(denied);
  expect(expired === 1 && errors.every((error) => error.status === 401), 'shared unauthorized reads still expire the session and reject every caller');
  expect(calls.every((call) => call.options.cache === 'no-store' && call.options.credentials === 'same-origin'), 'reads keep no-store and same-origin cookies');
}
async function foreground() {
  const { window, document, context } = environment();
  const identity = { user: { id: '1', name: 'Fixture Admin', role_code: 'admin', updated_at: 'one' }, permissions: ['product:read'] };
  const calls = [];
  window.VoltixAPI = { request: async () => identity, get: () => { const call = deferred(); calls.push(call); return call.promise; },
    showError() {}, ApiError: Error };
  vm.runInContext(source('js/app.js'), context);
  await window.VoltixApp.ready;
  const transition = (focused) => { document.focused = focused; window.dispatchEvent(new Event(focused ? 'focus' : 'blur')); };
  transition(false); transition(true);
  expect(calls.length === 0, 'initial controller focus does not repeat identity and data initialization');
  document.body.dataset.ready = 'true';
  window.dispatchEvent(new Event('focus'));
  expect(calls.length === 0, 'focus without leaving the page does not trigger a refresh');
  let refreshed = 0; window.addEventListener('voltix:refresh', () => refreshed++);
  transition(false); transition(true); document.dispatchEvent(new Event('visibilitychange'));
  expect(calls.length === 1, 'focus and visibility share one foreground identity check');
  transition(false); transition(true);
  expect(calls.length === 1, 'foreground checks are also coalesced while pending');
  calls[0].resolve(identity); await settle();
  expect(refreshed === 1, 'a verified return refreshes business data');
  window.dispatchEvent(new Event('voltix:remote-change'));
  expect(calls.length === 2, 'cross-tab changes always revalidate the current identity');
  calls[1].resolve(identity); await settle();
  const restored = new Event('pageshow'); restored.persisted = true;
  window.dispatchEvent(restored);
  expect(document.getElementById('app-shell').hidden && calls.length === 3, 'back-forward restoration hides the shell until revalidated');
  calls[2].resolve(identity); await settle();
  expect(!document.getElementById('app-shell').hidden, 'valid back-forward restoration reveals the refreshed shell');
  transition(false); transition(true); calls[3].resolve({ ...identity, user: { ...identity.user, updated_at: 'two' } }); await settle();
  expect(window.location.reloads === 1, 'account changes still force a full permission and page reload');
  window.dispatchEvent(new Event('voltix:session-expired'));
  expect(window.VoltixApp.session === null && document.getElementById('app-shell').hidden
    && window.location.replacements.at(-1) === '../index.html', 'session expiry hides the workspace and returns to login');
}
async function pageRequests(page, permissions, expected) {
  const { window, context } = environment(), paths = [];
  window.location.pathname = '/pages/' + page + '.html';
  window.VoltixApp = { ready: Promise.resolve(), can: (permission) => permissions.includes(permission) };
  window.VoltixAPI = { all: async (url) => { paths.push(url); return []; }, get: async (url) => { paths.push(url); return { settings: {} }; }, showError() {} };
  vm.runInContext(source('js/data.js'), context); vm.runInContext(source('js/inventory-store.js'), context);
  await window.VoltixInventory.ready;
  expect(JSON.stringify(paths.sort()) === JSON.stringify(expected.sort()), page + ' loads only its required authorized resources');
  paths.length = 0;
  await Promise.all([window.VoltixInventory.refresh(), window.VoltixInventory.refresh()]);
  expect(paths.length === expected.length, page + ' joins concurrent refreshes but fetches again after initialization');
}
(async () => {
  await reads(); await mutations(); await security(); await foreground();
  const permissions = ['product:read', 'supplier:read', 'pos:sell', 'inventory:read', 'movement:read'];
  await pageRequests('products', permissions, ['/api/products', '/api/categories', '/api/suppliers', '/api/settings']);
  await pageRequests('inventory', permissions, ['/api/inventory', '/api/categories', '/api/suppliers', '/api/settings', '/api/stock-movements', '/api/inventory/summary']);
  await pageRequests('suppliers', permissions, ['/api/products', '/api/suppliers']);
  await pageRequests('products', ['product:read', 'pos:sell'], ['/api/products', '/api/categories', '/api/settings']);
  console.log(checks + ' frontend scheduling/security checks passed; no network or database used.');
})().catch((error) => { console.error(error); process.exitCode = 1; });
