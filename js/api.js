(function (window) {
  'use strict';
  let token = null;
  let tokenRequest = null;
  const reads = new Map();
  let pending = 0;
  let mounts = 0, mountFailed = false;
  const domReady = document.readyState === 'loading'
    ? new Promise((resolve) => document.addEventListener('DOMContentLoaded', resolve, { once: true })) : Promise.resolve();
  class ApiError extends Error {
    constructor(message, status = 0, code = 'NETWORK_ERROR', fields = {}, ambiguous = false) {
      super([message, ...Object.values(fields)].filter(Boolean).join(' '));
      Object.assign(this, { status, code, fields, ambiguous });
    }
  }
  const queryString = (query = {}) => new URLSearchParams(Object.entries(query)
    .filter(([, value]) => value !== '' && value !== null && value !== undefined)).toString();
  function feedback() {
    let element = document.getElementById('api-feedback');
    if (!element) {
      element = document.createElement('div');
      element.id = 'api-feedback'; element.className = 'form-feedback'; element.role = 'alert';
    }
    const shell = document.getElementById('app-shell');
    (shell?.hidden ? document.body : document.getElementById('main-content') || document.querySelector('main') || document.body).prepend(element);
    return element;
  }
  function showError(error) {
    if (error?.status === 401 && error?.code === 'UNAUTHENTICATED') return;
    const element = feedback(); element.hidden = false; element.dataset.state = 'error';
    element.replaceChildren(document.createTextNode(error?.message || 'The request could not be completed.'));
    if (!error?.ambiguous) {
      const retry = document.createElement('button'); retry.className = 'button button-outline'; retry.type = 'button'; retry.textContent = 'Reload page';
      retry.addEventListener('click', () => window.location.reload()); element.append(' ', retry);
    }
  }
  function clearError() { document.getElementById('api-feedback')?.setAttribute('hidden', ''); }
  function loading(write) {
    if (!window.VoltixApp) return;
    let element = document.getElementById('api-loading');
    if (!element) { element = document.createElement('p'); element.id = 'api-loading'; element.className = 'form-feedback'; element.role = 'status'; }
    const shell = document.getElementById('app-shell');
    (shell?.hidden ? document.body : document.getElementById('main-content') || document.body).prepend(element);
    element.textContent = write ? 'Saving…' : 'Loading…'; element.hidden = pending === 0;
  }
  async function csrf() {
    if (!tokenRequest) tokenRequest = request('/api/auth/csrf', { auth: false }).then((data) => data.csrf_token).finally(() => { tokenRequest = null; });
    return tokenRequest;
  }
  function request(path, options = {}) {
    const method = options.method || 'GET';
    if (!['GET', 'HEAD', 'OPTIONS'].includes(method)) {
      // A refresh after a mutation must never join a read started before it settled.
      reads.clear();
      return sendRequest(path, options).finally(() => reads.clear());
    }
    if (method !== 'GET' || options.signal || options.raw || options.body !== undefined) return sendRequest(path, options);
    const key = JSON.stringify([path, queryString(options.query), options.headers || {}, options.auth !== false, !!options.metadata]);
    if (!reads.has(key)) {
      const read = sendRequest(path, options).finally(() => { if (reads.get(key) === read) reads.delete(key); });
      reads.set(key, read);
    }
    return reads.get(key);
  }
  async function sendRequest(path, options = {}) {
    if (!/^\/api(?:\/|$)/.test(path)) throw new Error('Use a same-origin API path.');
    const { method = 'GET', body, query, headers = {}, auth = true, protect = true, raw = false, signal } = options;
    const write = !['GET', 'HEAD', 'OPTIONS'].includes(method);
    const requestHeaders = { Accept: raw ? 'text/csv' : 'application/json', ...headers };
    if (body !== undefined) requestHeaders['Content-Type'] = 'application/json';
    if (write && protect) requestHeaders['X-CSRF-Token'] = token || await csrf();
    const search = queryString(query);
    const button = write ? (document.activeElement?.matches('button') ? document.activeElement : document.activeElement?.closest('form')?.querySelector('[type="submit"]')) : null;
    const disabled = button?.disabled;
    if (button) button.disabled = true;
    pending++; document.body.setAttribute('aria-busy', 'true'); loading(write);
    try {
      let response;
      try {
        response = await window.fetch(path + (search ? '?' + search : ''), {
          method, credentials: 'same-origin', cache: 'no-store', headers: requestHeaders,
          body: body === undefined ? undefined : JSON.stringify(body), signal,
        });
      } catch (error) {
        if (error.name === 'AbortError') throw error;
        throw new ApiError(write ? 'Connection lost. The operation may have completed. Check the saved records before submitting again.' : 'Cannot reach Voltix. Check your connection and reload.', 0, 'NETWORK_ERROR', {}, write);
      }
      if (raw && response.ok && response.headers.get('Content-Type')?.startsWith('text/csv')) return response;
      let envelope;
      try { envelope = JSON.parse(await response.text()); }
      catch { throw new ApiError(write ? 'The server response was interrupted. Check saved records before submitting again.' : 'The server returned an invalid response.', response.status, 'INVALID_RESPONSE', {}, write); }
      if (!response.ok || envelope?.success !== true || !envelope.data || typeof envelope.data !== 'object') {
        const problem = envelope?.error || {};
        if (problem.code === 'CSRF_FAILED') token = null;
        if (response.status === 401 && problem.code === 'UNAUTHENTICATED' && auth) window.dispatchEvent(new Event('voltix:session-expired'));
        const ambiguous = write && response.status >= 500;
        throw new ApiError(ambiguous ? 'The server could not confirm the result. Check saved records before submitting again.' : problem.message || 'The request failed.', response.status, problem.code || 'INVALID_RESPONSE', problem.fields || {}, ambiguous);
      }
      if (envelope.data.csrf_token) token = envelope.data.csrf_token;
      if (options.metadata) return { data: envelope.data, headers: response.headers };
      return envelope.data;
    } finally {
      pending--; document.body.setAttribute('aria-busy', String(pending > 0)); loading(false);
      if (button?.isConnected) button.disabled = disabled;
    }
  }
  async function all(path, query = {}) {
    const items = [];
    // Retrieve the complete authorized result before client sorting or aggregation.
    for (let page = 1; ; page++) {
      const data = await request(path, { query: { ...query, page, per_page: 100 } });
      if (!Array.isArray(data.items) || !Number.isSafeInteger(data.total)) throw new ApiError('Invalid list response.', 500, 'INVALID_RESPONSE');
      items.push(...data.items);
      if (items.length >= data.total || data.items.length === 0) return items;
    }
  }
  async function download(path, query, fallback = 'voltix.csv') {
    const response = await request(path, { query, raw: true });
    const blob = await response.blob();
    const name = response.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/)?.[1] || fallback;
    const link = document.createElement('a'); link.href = URL.createObjectURL(blob); link.download = name.replace(/[^A-Za-z0-9._-]/g, '_');
    document.body.append(link); link.click(); link.remove(); setTimeout(() => URL.revokeObjectURL(link.href), 1000);
  }
  let channel;
  try { channel = new BroadcastChannel('voltix.refresh'); channel.onmessage = () => window.dispatchEvent(new Event('voltix:remote-change')); } catch { /* Refresh on focus remains available. */ }
  function changed() { window.dispatchEvent(new Event('voltix:data-changed')); channel?.postMessage('refresh'); }
  async function mount(work) {
    mounts++;
    await domReady;
    try { if (window.VoltixApp) await window.VoltixApp.ready; clearError(); await work(); }
    catch (error) { mountFailed = true; showError(error); }
    finally {
      mounts--;
      if (mounts === 0) {
        document.body.dataset.ready = mountFailed ? 'error' : 'true';
        const shell = document.getElementById('app-shell');
        if (shell && !mountFailed && window.VoltixApp?.session) shell.hidden = false;
      }
    }
  }
  async function busy(element, work) {
    if (element?.dataset.busy === 'true') return;
    if (element) { element.dataset.busy = 'true'; element.disabled = true; }
    try { return await work(); } finally { if (element) { element.dataset.busy = 'false'; element.disabled = false; } }
  }
  window.VoltixAPI = Object.freeze({ ApiError, request, get: (path, query) => request(path, { query }),
    post: (path, body, options = {}) => request(path, { ...options, method: 'POST', body }),
    patch: (path, body) => request(path, { method: 'PATCH', body }),
    delete: (path) => request(path, { method: 'DELETE' }), csrf, all, download, queryString, domReady, mount, busy, showError, clearError, changed });
})(window);
