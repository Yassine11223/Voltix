window.VoltixAPI.mount(async () => {
  'use strict';
  const api = window.VoltixAPI, data = window.VoltixData, $ = (id) => document.getElementById(id);
  const fields = {
    store_name: 'store-name', store_branch: 'store-branch', store_phone: 'store-phone', store_email: 'store-email',
    store_address: 'store-address', store_tax_id: 'store-tax-id', currency_symbol: 'currency-symbol', tax_rate: 'tax-rate',
    receipt_header: 'receipt-header', receipt_footer: 'receipt-footer', auto_print: 'auto-print', scan_sound: 'scan-sound',
    low_stock_threshold: 'low-stock-threshold', prevent_negative_stock: 'prevent-negative', auto_deduct_stock: 'auto-deduct',
  };
  let settings;
  function populate() {
    for (const [key, id] of Object.entries(fields)) {
      const input = $('setting-' + id);
      if (input.type === 'checkbox') input.checked = settings[key];
      else {
        if (input.tagName === 'SELECT' && ![...input.options].some((o) => o.value === settings[key])) input.add(new Option(settings[key], settings[key]));
        input.value = settings[key];
      }
    }
  }
  function toast(message, type = 'success') {
    const element = document.createElement('div'); element.className = 'toast toast-' + type; element.textContent = message;
    $('toast-container').append(element); setTimeout(() => element.remove(), 5000);
  }
  async function refresh() {
    const count = (path, allowed) => allowed ? api.get(path, { per_page: 1 }) : { total: 'Restricted' };
    const results = await Promise.all([api.get('/api/settings'), count('/api/users', window.VoltixApp.can('users:write')),
      count('/api/products', window.VoltixApp.can('product:read')), count('/api/sales', window.VoltixApp.can('sales:read:all') || window.VoltixApp.can('sales:read:own'))]);
    settings = results[0].settings; populate();
    $('metric-user-count').textContent = results[1].total; $('metric-product-count').textContent = results[2].total;
    $('metric-sales-count').textContent = results[3].total; $('metric-storage-size').textContent = 'PostgreSQL';
  }
  $('btn-save-settings').addEventListener('click', (event) => api.busy(event.currentTarget, async () => {
    try {
      const body = Object.fromEntries(Object.entries(fields).map(([key, id]) => { const input = $('setting-' + id); return [key, input.type === 'checkbox' ? input.checked : input.value]; }));
      body.tax_rate = data.decimal(data.cents(body.tax_rate)); body.low_stock_threshold = Number(body.low_stock_threshold);
      settings = (await api.patch('/api/settings', body)).settings; populate(); api.changed(); toast('Store settings saved.');
    } catch (error) { toast(error.message, 'error'); }
  }));
  document.querySelector('.storage-desc').textContent = 'Business records are stored in PostgreSQL. Database backup, restore and reset are unavailable in this application; use your database administration tools.';
  for (const id of ['btn-export-backup', 'file-restore-input', 'btn-reset-demo', 'btn-reset-confirm']) {
    $(id).disabled = true; $(id).title = 'Unavailable: no database backup, restore or reset API exists.'; $(id).setAttribute('aria-disabled', 'true');
  }
  $('btn-export-backup').append(' (unavailable)'); $('btn-reset-demo').append(' (unavailable)');
  $('file-restore-input').closest('label')?.setAttribute('aria-disabled', 'true');
  $('file-restore-input').closest('label')?.append(' (unavailable)');
  $('setting-tax-rate').step = '0.01';
  $('setting-auto-deduct').closest('.toggle-row')?.querySelector('.toggle-desc')?.replaceChildren('Checkout requires automatic stock deduction. Turning this off disables checkout.');
  $('setting-prevent-negative').closest('.toggle-row')?.querySelector('.toggle-desc')?.replaceChildren('Checkout and manual adjustments always reject insufficient stock.');
  document.querySelectorAll('.settings-nav-item').forEach((link) => link.addEventListener('click', () => {
    document.querySelectorAll('.settings-nav-item').forEach((item) => item.classList.toggle('active', item === link));
  }));
  window.addEventListener('voltix:refresh', () => refresh().catch(api.showError));
  window.VoltixSettings = { get: () => data.settings(settings), refresh };
  await refresh();
});
