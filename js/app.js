// Application-configured adjacency list: parent_id references another menu item's id.
window.VoltixNavigation = (() => {
  "use strict";
  const items = Object.freeze([
    { id: 'dashboard', parent_id: null, page: 'dashboard', label: 'Dashboard' },
    { id: 'pos', parent_id: null, page: 'pos', label: 'POS' },
    { id: 'catalog', parent_id: null, page: null, label: 'Catalog' },
    { id: 'products', parent_id: 'catalog', page: 'products', label: 'Products' },
    { id: 'inventory', parent_id: 'catalog', page: 'inventory', label: 'Inventory' },
    { id: 'sales', parent_id: null, page: 'sales', label: 'Sales' },
    { id: 'suppliers', parent_id: null, page: 'suppliers', label: 'Suppliers' },
    { id: 'reports', parent_id: null, page: 'reports', label: 'Reports' },
    { id: 'users', parent_id: null, page: 'users', label: 'Users' },
    { id: 'returns', parent_id: null, page: 'returns', label: 'Returns' },
    { id: 'settings', parent_id: null, page: 'settings', label: 'Settings' },
  ].map(Object.freeze));
  const pages = new Set(items.filter((item) => item.page !== null).map((item) => item.page));

  function tree(entries, canVisit) {
    if (!Array.isArray(entries)) throw new Error('Menu configuration must be an array.');
    const byId = new Map(), destinations = new Set(), children = new Map(), roots = [];
    for (const entry of entries) {
      if (!entry || typeof entry.id !== 'string' || !/^[a-z][a-z0-9-]*$/.test(entry.id)
          || typeof entry.label !== 'string' || !entry.label.trim()) throw new Error('Invalid menu item.');
      if (byId.has(entry.id)) throw new Error('Duplicate menu ID.');
      if (entry.parent_id !== null && (typeof entry.parent_id !== 'string' || !/^[a-z][a-z0-9-]*$/.test(entry.parent_id))) {
        throw new Error('Invalid menu parent ID.');
      }
      if (entry.page !== null) {
        if (!pages.has(entry.page)) throw new Error('Unknown menu destination.');
        if (destinations.has(entry.page)) throw new Error('Duplicate menu destination.');
        destinations.add(entry.page);
      }
      byId.set(entry.id, entry);
      children.set(entry.id, []);
    }
    for (const entry of entries) {
      if (entry.parent_id === null) roots.push(entry);
      else {
        const parent = byId.get(entry.parent_id);
        if (!parent) throw new Error('Unknown menu parent.');
        if (parent.page !== null) throw new Error('Menu parents must be groups.');
        children.get(parent.id).push(entry);
      }
    }
    // Visit every record, including disconnected groups and items that permissions would hide.
    const state = new Map();
    function visit(entry) {
      if (state.get(entry.id) === 'visiting') throw new Error('Circular menu relationship.');
      if (state.get(entry.id) === 'visited') return;
      state.set(entry.id, 'visiting');
      if (entry.parent_id !== null) visit(byId.get(entry.parent_id));
      state.set(entry.id, 'visited');
    }
    entries.forEach(visit);
    function visible(entry) {
      if (entry.page !== null) return canVisit(entry.page) ? { ...entry, children: [] } : null;
      const permitted = children.get(entry.id).map(visible).filter(Boolean);
      return permitted.length ? { ...entry, children: permitted } : null;
    }
    return roots.map(visible).filter(Boolean);
  }

  function render(container, entries, canVisit, currentPage, role) {
    const roots = tree(entries, canVisit);
    function renderItem(entry) {
      const item = document.createElement('li');
      item.dataset.menuId = entry.id;
      if (entry.parent_id !== null) item.dataset.parentId = entry.parent_id;
      if (entry.page === null) {
        const label = document.createElement('span');
        label.className = 'nav-group-label';
        label.textContent = entry.label;
        const list = document.createElement('ul');
        list.className = 'nav-list nav-children';
        list.setAttribute('aria-label', entry.label);
        list.append(...entry.children.map(renderItem));
        item.append(label, list);
      } else {
        const link = document.createElement('a');
        link.className = 'nav-link';
        link.href = entry.page + '.html';
        if (currentPage === entry.page + '.html') link.setAttribute('aria-current', 'page');
        const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        icon.classList.add('icon');
        icon.setAttribute('aria-hidden', 'true');
        const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
        use.setAttribute('href', '#icon-' + entry.page);
        icon.append(use);
        const text = document.createElement('span');
        text.textContent = entry.label;
        link.append(icon, text);
        if (role === 'staff' && ['products', 'inventory'].includes(entry.page)) {
          const note = document.createElement('span');
          note.className = 'nav-meta';
          note.textContent = 'View';
          link.append(note);
        }
        item.append(link);
      }
      return item;
    }
    // Build first, then replace: invalid configurations cannot append a partial menu.
    container.replaceChildren(...roots.map(renderItem));
  }
  return Object.freeze({ items, tree, render });
})();

(() => {
  "use strict";

  const api = window.VoltixAPI;
  const LOGIN_PATH = "../index.html";
  const shell = document.getElementById("app-shell");
  if (!shell) return;

  const app = { session: null, ready: null, can: (permission) => app.session?.permissions.includes(permission) === true };
  window.VoltixApp = app;
  const access = { dashboard: ['dashboard:read'], pos: ['pos:sell'], products: ['product:read'], inventory: ['inventory:read'],
    sales: ['sales:read:all', 'sales:read:own'], returns: ['returns:read:all', 'returns:read:own'],
    suppliers: ['supplier:read'], reports: ['reports:read'], users: ['users:write'], settings: ['settings:write'] };
  const allowed = (page) => (access[page] || []).some(app.can);

  function returnToLogin() {
    shell.hidden = true;
    try {
      sessionStorage.removeItem('voltix_cart');
      if (app.session) sessionStorage.removeItem('voltix.cart.' + app.session.id);
    } catch {
      // Navigation still works when browser storage has become unavailable.
    }
    app.session = null;
    window.location.replace(LOGIN_PATH);
  }

  window.addEventListener('voltix:session-expired', returnToLogin);
  async function start() {
  let identity;
  try { identity = await api.request('/api/auth/me', { auth: false }); }
  catch (error) { if (error.status === 401) returnToLogin(); throw error; }
  const session = Object.freeze({ ...identity.user, role: identity.user.role_code, permissions: Object.freeze(identity.permissions) });
  app.session = session;
  const pageName = window.location.pathname.split('/').pop().replace('.html', '');

  // Keep restricted pages hidden even when opened directly by URL.
  if (!allowed(pageName) || (shell.dataset.requiredRole && session.role !== shell.dataset.requiredRole)) {
    window.location.replace("dashboard.html");
    throw new api.ApiError('You do not have access to this page.', 403, 'FORBIDDEN');
  }

  const navList = document.getElementById("primary-navigation");
  const currentPage = window.location.pathname.split("/").pop();
  window.VoltixNavigation.render(navList, window.VoltixNavigation.items, allowed, currentPage, session.role);

  document.getElementById("current-user-name").textContent = session.name;
  document.getElementById("current-user-role").textContent = session.role;
  document.getElementById("user-avatar").textContent = session.name.trim().charAt(0).toUpperCase();
  document.getElementById("logout-button").addEventListener("click", (event) => api.busy(event.currentTarget, async () => {
    try { await api.post('/api/auth/logout'); api.changed(); returnToLogin(); }
    catch (error) { api.showError(error); }
  }));

  const sidebar = document.getElementById("app-sidebar");
  const workspace = document.getElementById("workspace");
  const menuButton = document.getElementById("menu-toggle");
  const closeButton = document.getElementById("close-sidebar");
  const backdrop = document.getElementById("sidebar-backdrop");
  const mobile = window.matchMedia("(max-width: 980px)");
  let sidebarOpen = false;

  function setSidebarOpen(open, restoreFocus = true) {
    sidebarOpen = open && mobile.matches;
    document.body.classList.toggle("sidebar-open", sidebarOpen);
    menuButton.setAttribute("aria-expanded", String(sidebarOpen));
    menuButton.setAttribute("aria-label", sidebarOpen ? "Close navigation" : "Open navigation");
    backdrop.hidden = !sidebarOpen;
    sidebar.inert = mobile.matches && !sidebarOpen;
    workspace.inert = sidebarOpen;
    if (sidebarOpen) {
      sidebar.setAttribute("role", "dialog");
      sidebar.setAttribute("aria-modal", "true");
      closeButton.focus();
    } else {
      sidebar.removeAttribute("role");
      sidebar.removeAttribute("aria-modal");
      if (restoreFocus && mobile.matches) menuButton.focus();
    }
  }

  menuButton.addEventListener("click", () => setSidebarOpen(!sidebarOpen));
  closeButton.addEventListener("click", () => setSidebarOpen(false));
  backdrop.addEventListener("click", () => setSidebarOpen(false));
  navList.addEventListener("click", (event) => {
    if (event.target.closest("a") && mobile.matches) setSidebarOpen(false, false);
  });
  document.addEventListener("keydown", (event) => {
    if (!sidebarOpen) return;
    if (event.key === "Escape") {
      event.preventDefault();
      setSidebarOpen(false);
    } else if (event.key === "Tab") {
      const targets = Array.from(sidebar.querySelectorAll("a[href], button:not(:disabled)"))
        .filter((element) => element.getClientRects().length > 0);
      const first = targets[0];
      const last = targets[targets.length - 1];
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    }
  });
  mobile.addEventListener("change", () => setSidebarOpen(false, false));
  setSidebarOpen(false, false);

  // This object shares the validated identity with page rendering, not business data.

  // Recheck pages restored from the browser's back/forward cache after logout.
  let checking;
  function recheck() {
    if (checking) return checking;
    checking = (async () => {
    try {
      const current = await api.get('/api/auth/me');
      if (JSON.stringify(current.permissions) !== JSON.stringify(session.permissions)
          || current.user.updated_at !== session.updated_at) { window.location.reload(); return false; }
      window.dispatchEvent(new Event('voltix:refresh'));
      return true;
    } catch (error) { api.showError(error); return false; }
    })().finally(() => { checking = null; });
    return checking;
  }
  window.addEventListener('pageshow', (event) => { if (event.persisted) { shell.hidden = true; recheck().then((valid) => { if (valid && app.session) shell.hidden = false; }); } });
  window.addEventListener('voltix:remote-change', recheck);
  // Focus and visibility usually describe the same return to the page. Check once
  // per foreground transition, without a time-based identity or business-data cache.
  let foreground = document.visibilityState === 'visible' && document.hasFocus();
  function foregroundChanged() {
    const current = document.visibilityState === 'visible' && document.hasFocus();
    const returned = current && !foreground;
    foreground = current;
    // Initial navigation already checks identity and loads fresh authorized data.
    if (returned && document.body.dataset.ready === 'true') recheck();
  }
  window.addEventListener('blur', foregroundChanged);
  window.addEventListener('focus', foregroundChanged);
  document.addEventListener('visibilitychange', foregroundChanged);
  return session;
  }
  app.ready = start();
  app.ready.catch(api.showError);
})();
