window.VoltixAPI.mount(async () => {
  'use strict';
  const api = window.VoltixAPI, data = window.VoltixData, esc = data.esc, $ = (id) => document.getElementById(id);
  let range = '7days', tab = 'sales', generation = 0, currency = '', snapshot;
  const money = (value) => data.money(value, currency);
  const shiftDate = (date, days) => { const value = new Date(date + 'T12:00:00Z'); value.setUTCDate(value.getUTCDate() + days); return value.toISOString().slice(0, 10); };
  function filters() {
    const today = data.cairoDate();
    if (range === 'custom') {
      const from = $('date-start').value, to = $('date-end').value;
      if (!from || !to || from > to) throw new Error('Select a valid start and end date.');
      return { date_from: from, date_to: to };
    }
    return range === 'all' ? {} : { date_from: shiftDate(today, range === 'today' ? 0 : range === '30days' ? -29 : -6), date_to: today };
  }
  const exportSelect = document.createElement('select'); exportSelect.id = 'report-export-type'; exportSelect.className = 'date-input'; exportSelect.setAttribute('aria-label', 'Report to export');
  for (const [value, label] of [['summary','Financial summary'],['sales-trend','Sales trend'],['products','Products'],['cashiers','Cashiers'],['inventory','Inventory']]) exportSelect.add(new Option(label, value));
  $('btn-export-csv').before(exportSelect);
  function table(id, rows, columns) { $(id).innerHTML = rows.join('') || `<tr><td colspan="${columns}">No records for this period.</td></tr>`; }
  async function refresh() {
    const current = ++generation, query = filters();
    const group = !query.date_from || query.date_to > shiftDate(query.date_from, 31) ? 'month' : 'day';
    const [summary, trend, ranked, cashiers, inventory, stock, products, sales, users, configuration] = await Promise.all([
      api.get('/api/reports/summary', query), api.get('/api/reports/sales-trend', { ...query, group_by: group }),
      api.all('/api/reports/products', query), api.all('/api/reports/cashiers', query), api.all('/api/reports/inventory'),
      api.get('/api/inventory/summary'), api.all('/api/products'), api.all('/api/sales', query),
      window.VoltixApp.can('users:write') ? api.all('/api/users') : [], api.get('/api/settings'),
    ]);
    if (current !== generation) return;
    currency = configuration.settings.currency_symbol;
    snapshot = { summary, trend, ranked, cashiers, inventory, stock, products, sales };
    $('stat-total-revenue').textContent = money(summary.net_sales);
    $('stat-total-revenue').closest('.stat-card').querySelector('h2').textContent = 'Net Revenue';
    $('stat-revenue-note').textContent = 'Gross ' + money(summary.gross_sales) + ' · Refunds ' + money(summary.refunds);
    $('stat-total-orders').textContent = summary.sales_count; $('stat-aov').textContent = money(summary.average_sale); $('stat-items-sold').textContent = summary.units_sold;
    $('chart-timeframe-label').textContent = range === 'all' ? 'All time' : query.date_from + ' – ' + query.date_to;
    const buckets = new Map(trend.items.map((row) => [row.period, row]));
    const periods = [];
    if (group === 'day' && query.date_from) for (let day = query.date_from; day <= query.date_to; day = shiftDate(day, 1)) periods.push(day);
    else periods.push(...buckets.keys());
    const max = Math.max(1, ...trend.items.map((r) => Math.abs(Number(r.net_sales))));
    $('revenue-bars-chart').innerHTML = periods.map((period) => {
      const row = buckets.get(period), value = row?.net_sales || '0.00';
      const height = Math.max(0, Math.min(100, Math.abs(Number(value)) / max * 100));
      return `<div class="chart-bar-column"><div class="chart-tooltip">${esc(money(value))}</div><div class="chart-bar-track"><div class="chart-bar-fill" style="height:${height}%;${data.cents(value) < 0n ? 'background:var(--color-orange)' : ''}"></div></div><span class="chart-label">${esc(period)}</span></div>`;
    }).join('') || '<p>No sales or refunds in this period.</p>';
    $('payment-methods-breakdown').innerHTML = ['card','cash'].map((method) => {
      const total = data.sum(sales.filter((s) => s.payment_method === method).map((s) => s.total));
      const pct = data.cents(summary.gross_sales) ? Number(data.roundDivide(data.cents(total) * 100n, data.cents(summary.gross_sales))) : 0;
      return `<div class="payment-row"><div class="payment-info"><strong>${method === 'card' ? 'Card Payments' : 'Cash Sales'}</strong><span>${esc(money(total))} (${pct}%)</span></div><div class="progress-track"><div class="progress-fill ${method}" style="width:${pct}%"></div></div></div>`;
    }).join('');
    $('transaction-count-badge').textContent = sales.length + ' records';
    table('sales-table-body', sales.map((s) => `<tr><td><strong>${esc(s.sale_code)}</strong></td><td>${esc(data.dateTime(s.sold_at))}</td><td>${esc(s.cashier_name)}</td><td>${s.units_sold} units</td><td><span class="badge badge-neutral">${esc(s.payment_method)}</span></td><td class="text-right"><strong>${esc(data.money(s.total, s.currency_symbol))}</strong></td></tr>`), 6);
    $('stat-inv-total').textContent = stock.total_products; $('stat-inv-value').textContent = money(stock.inventory_value);
    $('stat-inv-low').textContent = stock.low_stock_count; $('stat-inv-out').textContent = stock.out_of_stock_count;
    $('category-distribution-list').innerHTML = stock.by_category.map((c) => {
      const pct = stock.total_units ? Math.round(c.units / stock.total_units * 100) : 0;
      return `<div class="category-row"><div class="payment-info"><strong>${esc(c.name)}</strong><span>${c.units} in stock (${pct}%)</span></div><div class="progress-track"><div class="progress-fill" style="width:${pct}%"></div></div></div>`;
    }).join('') || '<p>No active inventory.</p>';
    table('top-products-table-body', ranked.map((r, index) => {
      const p = products.find((p) => p.id === r.product_id), balance = inventory.find((p) => p.product_id === r.product_id);
      return `<tr><td><strong>#${index + 1}</strong></td><td><strong>${esc(r.product_name)}</strong></td><td><span class="badge badge-neutral">${esc(p?.category_name || 'Unavailable')}</span></td><td><span class="badge ${balance?.stock > 0 ? 'badge-success' : 'badge-danger'}">${balance ? balance.stock : 'Unavailable'}</span></td><td>${r.units_sold} units</td><td class="text-right"><strong>${esc(money(r.net_sales))}</strong></td></tr>`;
    }), 6);
    table('staff-performance-table-body', cashiers.map((c) => {
      const user = users.find((u) => u.id === c.cashier_id), own = sales.filter((s) => s.cashier_id === c.cashier_id);
      const units = own.reduce((n, s) => n + s.units_sold, 0);
      const average = c.sales_count ? data.decimal(data.roundDivide(data.cents(c.gross_sales), BigInt(c.sales_count))) : '0.00';
      return `<tr><td><strong>${esc(c.cashier_name)}</strong></td><td><span class="badge badge-neutral">${esc(user?.role_code || 'Not shared')}</span></td><td>${c.sales_count} sales</td><td>${units} units</td><td>${esc(money(average))}</td><td class="text-right"><strong>${esc(money(c.net_sales))}</strong></td></tr>`;
    }), 6);
    $('top-products-table-body').closest('table').querySelector('th:last-child').textContent = 'Net Revenue';
    $('staff-performance-table-body').closest('table').querySelector('th:last-child').textContent = 'Net Revenue';
    api.clearError();
  }
  document.querySelectorAll('.date-btn').forEach((button) => button.addEventListener('click', () => {
    range = button.dataset.range; document.querySelectorAll('.date-btn').forEach((b) => b.classList.toggle('active', b === button)); refresh().catch(api.showError);
  }));
  $('btn-apply-custom-date').addEventListener('click', () => { range = 'custom'; document.querySelectorAll('.date-btn').forEach((b) => b.classList.remove('active')); refresh().catch(api.showError); });
  for (const [name, view] of [['sales','sales'],['products','products'],['staff','staff']]) $('tab-btn-' + name).addEventListener('click', () => {
    tab = name;
    for (const part of ['sales','products','staff']) { $('view-' + part).hidden = part !== view; $('view-' + part).classList.toggle('active', part === view); $('tab-btn-' + part).classList.toggle('active', part === name); $('tab-btn-' + part).setAttribute('aria-selected', String(part === name)); }
    exportSelect.value = name === 'staff' ? 'cashiers' : name === 'products' ? 'products' : 'summary';
  });
  $('btn-export-csv').addEventListener('click', (event) => api.busy(event.currentTarget, async () => {
    try { const type = exportSelect.value; await api.download('/api/reports/' + type + '/export', type === 'inventory' ? {} : { ...filters(), ...(type === 'sales-trend' ? { group_by: 'day' } : {}) }); }
    catch (error) { api.showError(error); }
  }));
  $('btn-print-report').addEventListener('click', () => window.print());
  window.addEventListener('voltix:refresh', () => refresh().catch(api.showError));
  window.VoltixReports = { refresh, getSnapshot: () => snapshot };
  await refresh();
});
