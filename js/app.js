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

  const navigation = [
    ["dashboard", "Dashboard"], ["pos", "POS"], ["products", "Products"],
    ["inventory", "Inventory"], ["sales", "Sales"], ["suppliers", "Suppliers"],
    ["reports", "Reports"], ["users", "Users"], ["returns", "Returns"],
    ["settings", "Settings"]
  ];
  const navList = document.getElementById("primary-navigation");
  const currentPage = window.location.pathname.split("/").pop();

  navigation.forEach(([page, label]) => {
    if (!allowed(page)) return;
    const item = document.createElement("li");
    const link = document.createElement("a");
    link.className = "nav-link";
    link.href = page + ".html";
    if (currentPage === page + ".html") link.setAttribute("aria-current", "page");

    const icon = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    icon.classList.add("icon");
    icon.setAttribute("aria-hidden", "true");
    const use = document.createElementNS("http://www.w3.org/2000/svg", "use");
    use.setAttribute("href", "#icon-" + page);
    icon.append(use);
    const text = document.createElement("span");
    text.textContent = label;
    link.append(icon, text);

    if (session.role === "staff" && ["products", "inventory"].includes(page)) {
      const note = document.createElement("span");
      note.className = "nav-meta";
      note.textContent = "View";
      link.append(note);
    }
    item.append(link);
    navList.append(item);
  });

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
