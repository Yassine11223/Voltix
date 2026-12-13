'use strict';
// Offline scheduling and navigation regressions. DOM doubles only; no browser, .env, network or database.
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
  constructor(tagName = 'div', ownerDocument = null) {
    super(); this.tagName = tagName.toUpperCase(); this.ownerDocument = ownerDocument;
    this.dataset = {}; this.hidden = false; this.isConnected = true; this.children = []; this.parentElement = null;
    this.attributes = new Map(); this.classes = new Set(); this.focusCount = 0; this._text = '';
    this.classList = { add: (...values) => values.forEach((value) => this.classes.add(value)),
      contains: (value) => this.classes.has(value), toggle: (value, force) => {
        const present = force === undefined ? !this.classes.has(value) : force;
        if (present) this.classes.add(value); else this.classes.delete(value); return present;
      } };
  }
  get className() { return [...this.classes].join(' '); }
  set className(value) { this.classes = new Set(value.split(/\s+/).filter(Boolean)); }
  get textContent() { return this._text + this.children.map((child) => typeof child === 'string' ? child : child.textContent).join(''); }
  set textContent(value) { this.replaceChildren(); this._text = String(value); }
  setAttribute(name, value) { this.attributes.set(name, String(value)); if (name === 'href') this.href = String(value); }
  getAttribute(name) { return name === 'href' ? this.href ?? null : this.attributes.get(name) ?? null; }
  removeAttribute(name) { this.attributes.delete(name); }
  append(...items) {
    for (const item of items) {
      if (typeof item !== 'string') { item.remove(); item.parentElement = this; }
      this.children.push(item);
    }
  }
  prepend(...items) { const previous = [...this.children]; this.replaceChildren(...items, ...previous); }
  replaceChildren(...items) {
    for (const child of this.children) if (typeof child !== 'string') child.parentElement = null;
    this.children = []; this._text = ''; this.append(...items);
  }
  remove() {
    if (this.parentElement) this.parentElement.children = this.parentElement.children.filter((child) => child !== this);
    this.parentElement = null;
  }
  matches(selector) {
    return selector.split(',').some((part) => {
      part = part.trim();
      if (part === '*') return true;
      if (part === 'a[href]') return this.tagName === 'A' && this.href !== undefined;
      if (part === 'button:not(:disabled)') return this.tagName === 'BUTTON' && !this.disabled;
      if (/^[a-z]+$/i.test(part)) return this.tagName === part.toUpperCase();
      throw new Error('Unsupported DOM-double selector: ' + part);
    });
  }
  closest(selector) { for (let node = this; node; node = node.parentElement) if (node.matches(selector)) return node; return null; }
  querySelectorAll(selector) {
    return this.children.flatMap((child) => typeof child === 'string' ? []
      : [...(child.matches(selector) ? [child] : []), ...child.querySelectorAll(selector)]);
  }
  getClientRects() {
    for (let node = this; node; node = node.parentElement) if (node.hidden) return [];
    return [{}];
  }
  focus() { this.focusCount++; this.ownerDocument.activeElement = this; }
}
function environment({ mobile = false } = {}) {
  const elements = new Map();
  const document = new EventTarget();
  const tags = { 'app-sidebar': 'aside', 'primary-navigation': 'ul', 'close-sidebar': 'button',
    'menu-toggle': 'button', 'logout-button': 'button', 'sidebar-backdrop': 'button' };
  Object.assign(document, { readyState: 'complete', visibilityState: 'visible', focused: true, body: new Element('body', document), activeElement: null,
    getElementById: (id) => { if (!elements.has(id)) elements.set(id, new Element(tags[id] || 'div', document)); return elements.get(id); },
    createElement: (tag) => new Element(tag, document), createElementNS: (namespace, tag) => new Element(tag, document), createTextNode: (text) => text,
    hasFocus: () => document.focused });
  const element = (id) => document.getElementById(id), brand = document.createElement('a'); brand.href = 'dashboard.html';
  element('app-sidebar').append(brand, element('close-sidebar'), element('primary-navigation'), element('logout-button'));
  element('workspace').append(element('menu-toggle'));
  element('app-shell').append(element('app-sidebar'), element('sidebar-backdrop'), element('workspace'));
  document.body.append(element('app-shell'));
  const media = Object.assign(new EventTarget(), { matches: mobile });
  const window = new EventTarget();
  Object.assign(window, { location: { pathname: '/pages/products.html', reloads: 0, replacements: [],
    reload() { this.reloads++; }, replace(url) { this.replacements.push(url); } },
    matchMedia: () => media });
  const removedKeys = [];
  const context = vm.createContext({ window, document, location: window.location, Event, URLSearchParams, Intl, Date, setTimeout,
    BroadcastChannel: class { postMessage() {} }, sessionStorage: { removeItem(key) { removedKeys.push(key); } } });
  return { window, document, context, media, removedKeys };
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
function equal(actual, expected, label) { assert.deepEqual(JSON.parse(JSON.stringify(actual)), expected, label); checks++; }
function rejects(action, pattern, label) { assert.throws(action, pattern, label); checks++; }
const legacyPages = ['dashboard', 'pos', 'products', 'inventory', 'sales', 'suppliers', 'reports', 'users', 'returns', 'settings'];
const legacyLabels = ['Dashboard', 'POS', 'Products', 'Inventory', 'Sales', 'Suppliers', 'Reports', 'Users', 'Returns', 'Settings'];
const staffPermissions = ['dashboard:read', 'product:read', 'inventory:read', 'movement:read', 'pos:sell',
  'sales:read:own', 'returns:process:own', 'returns:read:own'];
const adminPermissions = [...staffPermissions, 'product:write', 'product:delete', 'inventory:write', 'sales:read:all',
  'sales:export', 'returns:process:all', 'returns:read:all', 'returns:override', 'supplier:read', 'supplier:write',
  'supplier:delete', 'reports:read', 'users:write', 'settings:write'];
async function navigation({ role = 'admin', permissions = adminPermissions, page = 'products', mobile = false,
  requiredRole, expectFailure = false, logoutError } = {}) {
  const env = environment({ mobile }), requests = [], errors = [], pending = [], changes = [];
  const identity = { user: { id: '1', name: 'Fixture User', role_code: role, updated_at: 'one' }, permissions };
  env.window.location.pathname = '/pages/' + page + '.html';
  if (requiredRole) env.document.getElementById('app-shell').dataset.requiredRole = requiredRole;
  env.window.VoltixAPI = {
    request: async (url, options) => { requests.push(['GET', url, options]); assert.equal(url, '/api/auth/me'); return identity; },
    get: async () => identity,
    post: async (url) => { requests.push(['POST', url]); assert.equal(url, '/api/auth/logout'); if (logoutError) throw logoutError; return {}; },
    busy: (element, work) => { const operation = Promise.resolve().then(work); pending.push(operation); return operation; },
    changed: () => changes.push('changed'), showError: (error) => errors.push(error),
    ApiError: class extends Error { constructor(message, status, code) { super(message); this.status = status; this.code = code; } },
  };
  vm.runInContext(source('js/app.js'), env.context);
  let failure;
  try { await env.window.VoltixApp.ready; } catch (error) { if (!expectFailure) throw error; failure = error; }
  return { ...env, requests, errors, pending, changes, failure, identity, menu: env.window.VoltixNavigation,
    list: env.document.getElementById('primary-navigation') };
}
const links = (list) => list.querySelectorAll('a[href]');
const itemById = (list, id) => list.querySelectorAll('li').find((item) => item.dataset.menuId === id);
function click(element) {
  const event = new Event('click', { bubbles: true, cancelable: true });
  Object.defineProperty(event, 'target', { value: element });
  for (let node = element; node; node = node.parentElement) node.dispatchEvent(event);
}
function key(document, name, shift = false) {
  const event = new Event('keydown', { cancelable: true });
  Object.assign(event, { key: name, shiftKey: shift }); document.dispatchEvent(event); return event;
}
async function hierarchy() {
  const { menu, document } = await navigation();
  const group = (id, parent_id = null) => ({ id, parent_id, page: null, label: id });
  const page = (id, destination = id, parent_id = null) => ({ id, parent_id, page: destination, label: destination });
  // Child-before-parent input and three rendered levels exercise lookup and recursion independently of declaration order.
  const entries = [page('inventory', 'inventory', 'stock'), group('stock', 'catalog'),
    page('products', 'products', 'catalog'), group('catalog'), page('dashboard'), group('empty')];
  const original = JSON.stringify(entries), container = document.createElement('ul');
  equal(menu.tree(entries, () => true).map((item) => item.id), ['catalog', 'dashboard'], 'empty groups are removed and roots keep their order');
  menu.render(container, entries, () => true, 'inventory.html', 'admin');
  equal(links(container).map((link) => link.href), ['inventory.html', 'products.html', 'dashboard.html'], 'recursive rendering reaches a grandchild and preserves sibling order');
  const inventory = itemById(container, 'inventory'), stock = itemById(container, 'stock');
  expect(inventory.parentElement.parentElement === stock && stock.parentElement.parentElement === itemById(container, 'catalog'),
    'rendered children belong to their configured parents at every level');
  expect(inventory.dataset.parentId === 'stock' && stock.dataset.parentId === 'catalog', 'DOM records retain the self-referencing parent IDs');
  expect(links(container)[0].getAttribute('aria-current') === 'page', 'a deeply nested current page stays active');
  equal(JSON.stringify(entries), original, 'tree building and rendering do not mutate configuration');
  menu.render(container, entries, () => true, 'inventory.html', 'admin');
  expect(links(container).length === 3 && container.querySelectorAll('li').length === 5, 'rendering again replaces the tree without duplicate entries');
  menu.render(container, entries, (destination) => destination === 'inventory', 'inventory.html', 'staff');
  equal(links(container).map((link) => link.href), ['inventory.html'], 'only permitted descendants are rendered');
  expect(!!itemById(container, 'catalog') && !!itemById(container, 'stock'), 'permitted descendants keep both structural ancestors');
  menu.render(container, entries, () => false, '', 'staff');
  expect(container.children.length === 0, 'groups with no permitted descendants disappear recursively');
  equal(menu.tree([], () => true), [], 'an empty configuration is valid');

  const invalid = [
    [null, /must be an array/, 'non-array configuration'],
    [[null], /Invalid menu item/, 'null item'],
    [[{ ...page('products'), id: '' }], /Invalid menu item/, 'empty ID'],
    [[{ ...page('products'), label: ' ' }], /Invalid menu item/, 'empty label'],
    [[page('products'), page('products')], /Duplicate menu ID/, 'duplicate ID'],
    [[page('products'), page('copy', 'products')], /Duplicate menu destination/, 'duplicate destination'],
    [[{ ...page('products'), parent_id: undefined }], /Invalid menu parent ID/, 'missing parent field'],
    [[{ ...page('products'), parent_id: 3 }], /Invalid menu parent ID/, 'non-string parent'],
    [[page('products', 'products', 'missing')], /Unknown menu parent/, 'missing parent'],
    [[page('products'), page('inventory', 'inventory', 'products')], /parents must be groups/, 'page used as a structural parent'],
    [[group('loop', 'loop')], /Circular menu relationship/, 'self-parenting'],
    [[group('first', 'second'), group('second', 'first')], /Circular menu relationship/, 'two-node cycle'],
    [[page('dashboard'), group('first', 'second'), group('second', 'third'), group('third', 'first')],
      /Circular menu relationship/, 'disconnected three-node cycle'],
    [[page('outside', '../index')], /Unknown menu destination/, 'path traversal destination'],
    [[page('unknown')], /Unknown menu destination/, 'unknown page'],
  ];
  for (const [configuration, pattern, label] of invalid) {
    rejects(() => menu.tree(configuration, () => false), pattern, label + ' is rejected even when permissions hide all links');
  }
  let permissionCalls = 0;
  rejects(() => menu.tree([page('dashboard'), page('products', 'products', 'missing')], () => { permissionCalls++; return true; }),
    /Unknown menu parent/, 'the whole graph is validated before checking visibility');
  expect(permissionCalls === 0, 'invalid configuration never reaches permission filtering');
  rejects(() => menu.render(container, [group('loop', 'loop')], () => true, '', 'admin'),
    /Circular menu relationship/, 'invalid trees are rejected before rendering');
  expect(container.children.length === 0, 'invalid trees cannot leave partial menu markup');
  const unsafe = '<img src=x onerror=alert(1)>';
  menu.render(container, [{ ...group('catalog'), label: unsafe }, { ...page('products', 'products', 'catalog'), label: unsafe }],
    () => true, '', 'admin');
  expect(container.querySelectorAll('img').length === 0 && links(container)[0].textContent === unsafe, 'labels are rendered as literal text');
}
async function navigationCompatibility() {
  const admin = await navigation(), { list, menu } = admin;
  equal(links(list).map((link) => link.href), legacyPages.map((page) => page + '.html'), 'all ten original Admin destinations keep their order');
  equal(links(list).map((link) => link.textContent), legacyLabels, 'original Admin labels are unchanged');
  equal(links(list).map((link) => link.querySelectorAll('use')[0].getAttribute('href')),
    legacyPages.map((page) => '#icon-' + page), 'all original link icons are preserved');
  expect(links(list).every((link) => link.className === 'nav-link'), 'page links retain their existing styling class');
  expect(Object.isFrozen(menu.items) && menu.items.every(Object.isFrozen), 'production menu records are immutable');
  expect(new Set(menu.items.map((item) => item.id)).size === 11 && menu.items.every((item) => item.parent_id === null || typeof item.parent_id === 'string'),
    'production configuration contains unique IDs and explicit nullable parent IDs');
  const catalog = itemById(list, 'catalog'), children = catalog.querySelectorAll('ul')[0];
  expect(catalog.children[0].textContent === 'Catalog' && children.getAttribute('aria-label') === 'Catalog', 'Catalog has a visible label and a named child list');
  expect(!children.hidden && catalog.querySelectorAll('button').length === 0, 'Catalog remains expanded without adding disclosure controls');
  equal(catalog.querySelectorAll('li').map((item) => item.dataset.menuId), ['products', 'inventory'], 'Catalog contains exactly Products and Inventory');
  expect(admin.requests.length === 1 && admin.requests[0][1] === '/api/auth/me' && admin.errors.length === 0, 'menu startup reuses the existing identity request without extra API calls');
  for (const page of legacyPages) {
    const current = await navigation({ page });
    equal(links(current.list).filter((link) => link.getAttribute('aria-current') === 'page').map((link) => link.href),
      [page + '.html'], page + ' retains exactly one active navigation link');
  }
  const staff = await navigation({ role: 'staff', permissions: staffPermissions });
  const staffPages = ['dashboard', 'pos', 'products', 'inventory', 'sales', 'returns'];
  equal(links(staff.list).map((link) => link.href), staffPages.map((page) => page + '.html'), 'Staff keep the original six permitted destinations');
  equal(links(staff.list).map((link) => link.textContent), ['Dashboard', 'POS', 'ProductsView', 'InventoryView', 'Sales', 'Returns'],
    'Staff keep their labels and only Products/Inventory receive View badges');
  const badges = staff.list.querySelectorAll('span').filter((span) => span.className === 'nav-meta');
  expect(badges.length === 2 && badges.every((badge) => badge.textContent === 'View'), 'both Staff View badges retain the styling class');
  const limited = await navigation({ role: 'staff', permissions: ['inventory:read'], page: 'inventory' });
  equal(links(limited.list).map((link) => link.href), ['inventory.html'], 'Inventory remains accessible when the user cannot view Products');
  expect(!!itemById(limited.list, 'catalog'), 'a permitted child keeps its Catalog parent');
  const noCatalog = await navigation({ permissions: ['dashboard:read'], page: 'dashboard' });
  expect(!itemById(noCatalog.list, 'catalog'), 'Catalog is hidden without product or inventory permission');
  const roleOnly = await navigation({ role: 'admin', permissions: staffPermissions });
  equal(links(roleOnly.list).map((link) => link.href), staffPages.map((page) => page + '.html'), 'an Admin role label cannot grant missing server-provided permissions');
  const denied = await navigation({ role: 'staff', permissions: staffPermissions, page: 'users', expectFailure: true });
  expect(denied.failure?.status === 403 && denied.list.children.length === 0
    && denied.window.location.replacements.at(-1) === 'dashboard.html', 'direct unauthorized pages retain the existing redirect and do not render a menu');
  const required = await navigation({ role: 'staff', permissions: staffPermissions, requiredRole: 'admin', expectFailure: true });
  expect(required.failure?.status === 403, 'existing required-role page checks remain enforced');
}
async function mobileNavigation() {
  const env = await navigation({ mobile: true, role: 'staff', permissions: staffPermissions });
  const { document, media, list } = env, element = (id) => document.getElementById(id);
  const sidebar = element('app-sidebar'), workspace = element('workspace'), toggle = element('menu-toggle'), backdrop = element('sidebar-backdrop');
  const open = () => click(toggle);
  const closed = () => toggle.getAttribute('aria-expanded') === 'false' && backdrop.hidden && sidebar.inert && !workspace.inert;
  expect(closed(), 'mobile sidebar starts closed with workspace access restored');
  open();
  expect(document.body.classList.contains('sidebar-open') && toggle.getAttribute('aria-expanded') === 'true'
    && !backdrop.hidden && !sidebar.inert && workspace.inert, 'mobile toggle opens the sidebar and controls inert/backdrop state');
  expect(sidebar.getAttribute('role') === 'dialog' && sidebar.getAttribute('aria-modal') === 'true'
    && document.activeElement === element('close-sidebar'), 'opening keeps dialog semantics and focuses Close');
  const targets = sidebar.querySelectorAll('a[href], button:not(:disabled)'), first = targets[0], last = targets.at(-1);
  last.focus(); expect(key(document, 'Tab').defaultPrevented && document.activeElement === first, 'Tab wraps from Logout to the first sidebar link');
  first.focus(); expect(key(document, 'Tab', true).defaultPrevented && document.activeElement === last, 'Shift+Tab wraps to Logout');
  element('close-sidebar').focus(); expect(!key(document, 'Tab').defaultPrevented, 'normal Tab movement is not intercepted');
  click(itemById(list, 'catalog').children[0]);
  expect(toggle.getAttribute('aria-expanded') === 'true' && !itemById(list, 'catalog').querySelectorAll('ul')[0].hidden,
    'clicking the Catalog label keeps its children and the sidebar expanded');
  const focusBeforeLink = toggle.focusCount;
  click(itemById(list, 'inventory').querySelectorAll('use')[0]);
  expect(closed() && toggle.focusCount === focusBeforeLink, 'a nested SVG link click closes mobile navigation without stealing navigation focus');
  open(); expect(key(document, 'Escape').defaultPrevented && closed() && document.activeElement === toggle, 'Escape closes mobile navigation and restores toggle focus');
  expect(sidebar.getAttribute('role') === null && sidebar.getAttribute('aria-modal') === null, 'closing removes dialog semantics');
  expect(!key(document, 'Escape').defaultPrevented, 'Escape outside the closed sidebar is unaffected');
  open(); click(backdrop); expect(closed() && document.activeElement === toggle, 'backdrop closes the sidebar and restores focus');
  open(); click(element('close-sidebar')); expect(closed() && document.activeElement === toggle, 'Close button restores focus');
  open(); element('logout-button').disabled = true;
  const lastEnabled = links(list).at(-1); lastEnabled.focus();
  expect(key(document, 'Tab').defaultPrevented && document.activeElement === first, 'focus wrapping excludes disabled controls and includes nested links');
  element('logout-button').disabled = false;
  media.matches = false; media.dispatchEvent(new Event('change'));
  expect(!document.body.classList.contains('sidebar-open') && !sidebar.inert && !workspace.inert && backdrop.hidden,
    'changing to desktop closes the overlay and leaves both regions usable');
  const focusBeforeDesktop = toggle.focusCount;
  click(itemById(list, 'products').querySelectorAll('use')[0]);
  expect(toggle.focusCount === focusBeforeDesktop && !key(document, 'Escape').defaultPrevented, 'desktop links and keyboard events do not invoke mobile closing');
  media.matches = true; media.dispatchEvent(new Event('change'));
  expect(closed(), 'returning to mobile leaves the sidebar safely closed');
  open(); click(element('logout-button')); await Promise.all(env.pending);
  equal(env.requests.map((request) => request.slice(0, 2)), [['GET', '/api/auth/me'], ['POST', '/api/auth/logout']], 'Logout uses the same existing API route');
  expect(env.window.VoltixApp.session === null && element('app-shell').hidden
    && env.window.location.replacements.at(-1) === '../index.html' && env.changes.length === 1, 'Logout clears identity, hides the shell and returns to Login');
  equal(env.removedKeys, ['voltix_cart', 'voltix.cart.1'], 'Logout retains per-user cart cleanup');
  const failed = await navigation({ logoutError: new Error('Offline logout fixture') });
  click(failed.document.getElementById('logout-button')); await Promise.all(failed.pending);
  expect(failed.errors.length === 1 && failed.window.VoltixApp.session !== null && failed.window.location.replacements.length === 0,
    'a failed Logout keeps the existing session and displays the error');
}
(async () => {
  await reads(); await mutations(); await security(); await foreground();
  const permissions = ['product:read', 'supplier:read', 'pos:sell', 'inventory:read', 'movement:read'];
  await pageRequests('products', permissions, ['/api/products', '/api/categories', '/api/suppliers', '/api/settings']);
  await pageRequests('inventory', permissions, ['/api/inventory', '/api/categories', '/api/suppliers', '/api/settings', '/api/stock-movements', '/api/inventory/summary']);
  await pageRequests('suppliers', permissions, ['/api/products', '/api/suppliers']);
  await pageRequests('products', ['product:read', 'pos:sell'], ['/api/products', '/api/categories', '/api/settings']);
  const existingChecks = checks;
  await hierarchy(); await navigationCompatibility(); await mobileNavigation();
  console.log(existingChecks + ' existing frontend scheduling/security checks passed.');
  console.log((checks - existingChecks) + ' navigation hierarchy/visibility/mobile DOM checks passed.');
  console.log(checks + ' total offline frontend checks passed; no browser, network or database used.');
})().catch((error) => { console.error(error); process.exitCode = 1; });
