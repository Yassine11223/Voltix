window.VoltixAPI.mount(async () => {
  'use strict';
  const api = window.VoltixAPI, data = window.VoltixData, app = window.VoltixApp;
  const $ = (id) => document.getElementById(id), esc = data.esc;
  let loading = false;
  async function refresh() {
    if (loading) return;
    loading = true;
    try {
      const today = data.cairoDate();
      const [overview, daily, result] = await Promise.all([api.get('/api/dashboard'), api.get('/api/dashboard', { date_from: today, date_to: today }), api.get('/api/settings')]);
      const money = (value, symbol = result.settings.currency_symbol) => data.money(value, symbol);
      const admin = app.session.role === 'admin';
      const cards = [
        ['Total products', overview.total_products, 'Active catalog items', 'products'],
        ['Total stock units', overview.total_units.toLocaleString(), 'Across active SKUs', 'inventory'],
        ['Low-stock products', overview.low_stock_count, 'Needs attention', 'stock'],
        ['Out-of-stock products', overview.out_of_stock_count, 'Unavailable now', 'stock'],
      ];
      if (Object.hasOwn(overview, 'inventory_value')) cards.push(['Inventory value', money(overview.inventory_value), 'At cost', 'revenue']);
      cards.push([admin ? "Today's sales" : 'Your sales today', daily.sales_count, 'Completed transactions', 'sales']);
      cards.push([admin ? "Today's net revenue" : 'Your net revenue today', money(daily.net_sales), 'Gross ' + money(daily.gross_sales) + ' · Refunds ' + money(daily.refunds), 'revenue']);
      $('dashboard-stats').classList.toggle('staff-stats', !admin);
      $('dashboard-stats').innerHTML = cards.map(([title, value, note, icon]) => `<article class="stat-card${icon === 'stock' ? ' stock-card' : ''}"><div class="stat-top"><h2>${esc(title)}</h2><span class="stat-icon"><svg class="icon" aria-hidden="true"><use href="#icon-${icon}"/></svg></span></div><p class="stat-value">${esc(value)}</p><p class="stat-note">${esc(note)}</p></article>`).join('');
      const heading = admin ? 'Recent transactions' : 'Your recent transactions';
      $('transactions-heading').textContent = heading; $('transactions-caption').textContent = heading;
      $('transactions-description').textContent = admin ? 'Recent sales from all staff.' : 'Your own sales from the last seven days.';
      $('transaction-columns').innerHTML = (admin ? ['Transaction', 'Staff', 'Date', 'Total', 'Status'] : ['Transaction', 'Date', 'Total', 'Status']).map((label) => `<th scope="col">${label}</th>`).join('');
      $('transactions-body').innerHTML = overview.recent_sales.map((sale) => `<tr><th scope="row">${esc(sale.sale_code)}</th>${admin ? `<td>${esc(sale.cashier_name)}</td>` : ''}<td>${esc(data.dateTime(sale.sold_at))}</td><td>${esc(money(sale.total, sale.currency_symbol))}</td><td>${esc(sale.status.replaceAll('_', ' '))}</td></tr>`).join('');
      $('transactions-body').parentElement.parentElement.hidden = !overview.recent_sales.length;
      $('transactions-empty').textContent = overview.recent_sales.length ? '' : 'No sales recorded yet.';
      $('transactions-status').querySelector('span:last-child').textContent = overview.sales_count + ' sales available';
      $('stock-content').innerHTML = overview.low_stock_products.length ? `<ul class="stock-list">${overview.low_stock_products.map((p) => `<li><div><strong>${esc(p.name)}</strong><span>${esc(p.sku)}</span></div><span class="stock-count${p.stock === 0 ? ' stock-count-out' : ''}">${p.stock === 0 ? 'Out of stock' : p.stock + ' left'}</span></li>`).join('')}</ul>` : '<p class="stock-empty">No low-stock products.</p>';
      $('category-content').innerHTML = overview.stock_by_category.length ? `<ul class="category-list">${overview.stock_by_category.map((c) => `<li><div><strong>${esc(c.name)}</strong><span>${c.products} products</span></div><strong>${c.units} units</strong>${Object.hasOwn(c, 'inventory_value') ? `<span class="subtle">${esc(money(c.inventory_value))} at cost</span>` : ''}</li>`).join('')}</ul>` : '<p class="stock-empty">No inventory categories yet.</p>';
      api.clearError();
    } finally { loading = false; }
  }
  const admin = app.session.role === 'admin';
  $('welcome-message').textContent = 'Welcome back, ' + app.session.name + (admin ? ". Here's your store at a glance." : ". Here's your workspace for today.");
  $('workspace-role-badge').textContent = admin ? 'Admin workspace' : 'Staff workspace · View-only inventory';
  $('workspace-note-description').textContent = 'Open sales, products, and stock information from your workspace.';
  const actions = [['pos', 'New sale', 'pos:sell'], ['products', 'View products', 'product:read'], ['inventory', 'Manage inventory', 'inventory:write']];
  $('quick-actions').innerHTML = actions.filter(([, , permission]) => app.can(permission)).map(([page, title]) => `<a class="quick-action" href="${page}.html"><span class="quick-action-icon"><svg class="icon" aria-hidden="true"><use href="#icon-${page}"/></svg></span><span class="quick-action-copy"><strong>${title}</strong><span>Open ${page}</span></span></a>`).join('');
  window.addEventListener('voltix:refresh', () => refresh().catch(api.showError));
  window.VoltixDashboard = { refresh };
  await refresh();
});