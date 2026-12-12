(function (window) {
  'use strict';
  const api = window.VoltixAPI, data = window.VoltixData;
  let products = [], suppliers = [], categories = [], movements = [], settings = {}, summary, refreshing, writing = false;
  const can = (action) => window.VoltixApp.can(action === 'inventory:supervise' ? 'inventory:write' : action);
  async function refresh() {
    if (refreshing) return refreshing;
    refreshing = (async () => {
      const inventoryPage = location.pathname.endsWith('/inventory.html');
      const suppliersPage = location.pathname.endsWith('/suppliers.html');
      const result = await Promise.all([
        inventoryPage ? api.all('/api/inventory') : can('product:read') ? api.all('/api/products') : [],
        !suppliersPage && can('product:read') ? api.all('/api/categories') : [],
        can('supplier:read') ? api.all('/api/suppliers') : [],
        !suppliersPage && can('pos:sell') ? api.get('/api/settings') : { settings: {} },
        inventoryPage && can('movement:read') ? api.all('/api/stock-movements') : [],
        inventoryPage && can('inventory:read') ? api.get('/api/inventory/summary') : null,
      ]);
      products = result[0].map(data.product); categories = result[1]; suppliers = result[2].map(data.supplier);
      settings = data.settings(result[3].settings); movements = result[4].map(data.movement); summary = result[5];
    })().finally(() => { refreshing = null; });
    return refreshing;
  }
  async function write(work, project = (result) => result) {
    if (writing) return { ok: false, error: 'A change is already being saved.' };
    writing = true;
    try {
    let result;
    try { result = await work(); }
    catch (error) { return { ok: false, error: error.message, fields: error.fields, code: error.code, ambiguous: error.ambiguous }; }
    try { await refresh(); } catch { api.showError(new Error('Saved successfully, but the latest data could not be loaded. Reload before another change.')); }
    api.changed(); return { ok: true, data: project(result) };
    } finally { writing = false; }
  }
  const normalizeSku = (value) => String(value ?? '').trim().replace(/\s+/g, ' ').toUpperCase();
  function validateSku(value, id = '') {
    const sku = normalizeSku(value);
    if (!sku) return 'SKU is required.';
    return products.some((p) => p.id !== id && p.sku === sku) ? 'This SKU is already used by another product.' : '';
  }
  async function productFields(input, create) {
    let category = categories.find((c) => c.name.normalize('NFKC').trim().toLowerCase() === String(input.category).normalize('NFKC').trim().toLowerCase());
    if (!category) { category = (await api.post('/api/categories', { name: input.category })).category; categories.push(category); }
    const fields = { sku: input.sku, name: input.name, category_id: category.id, supplier_id: input.supplier || null,
      price: data.decimal(data.cents(input.price)), cost: data.decimal(data.cents(input.cost || '0')),
      low_stock_threshold: Number(input.lowStockThreshold), description: input.description || '' };
    // An empty new product needs no opening ledger entry; unused products remain deletable.
    if (create && Number(input.stock) !== 0) fields.initial_stock = Number(input.stock);
    return fields;
  }
  const supplierFields = (s) => Object.fromEntries(Object.entries({ name: 'name', contactPerson: 'contact_person', phone: 'phone', email: 'email', address: 'address', status: 'status' })
    .filter(([key]) => Object.hasOwn(s, key)).map(([key, field]) => [field, s[key]]));
  const status = (p) => p.stock_status || (p.stock <= 0 ? 'out' : p.stock <= p.lowStockThreshold ? 'low' : 'in-stock');
  const active = () => products.filter((p) => p.status === 'active');
  function getInventorySummary() {
    if (summary) return { totalProducts: summary.total_products, totalUnits: summary.total_units,
      lowStockCount: summary.low_stock_count, outOfStockCount: summary.out_of_stock_count, inventoryValue: summary.inventory_value };
    const list = active();
    return { totalProducts: list.length, totalUnits: list.reduce((n, p) => n + p.stock, 0), lowStockCount: list.filter((p) => status(p) === 'low').length,
      outOfStockCount: list.filter((p) => status(p) === 'out').length,
      inventoryValue: can('product:write') ? data.sum(list.map((p) => data.decimal(data.cents(p.cost) * BigInt(p.stock)))) : undefined };
  }
  function getStockByCategory() {
    return categories.map((c) => {
      const list = active().filter((p) => p.category_id === c.id);
      return { category: c.name, products: list.length, units: list.reduce((n, p) => n + p.stock, 0),
        value: can('product:write') ? data.sum(list.map((p) => data.decimal(data.cents(p.cost) * BigInt(p.stock)))) : undefined };
    }).filter((c) => c.products);
  }
  const getMovements = (filter = {}) => movements.filter((m) => (!filter.productId || m.productId === filter.productId)
    && (!filter.type || m.type === filter.type) && (!filter.user || (/^[0-9]+$/.test(filter.user) ? m.actor_id === filter.user : m.user.toLowerCase().includes(filter.user.toLowerCase()))));
  async function exportMovements(filter = {}) {
    const matching = [...new Set(getMovements({ user: filter.user }).map((m) => m.actor_id))];
    if (filter.user && matching.length !== 1) throw new Error('Choose one user from the history suggestions for a server CSV export.');
    return api.download('/api/stock-movements/export', { product_id: filter.productId, movement_type: filter.type, actor_id: filter.user ? matching[0] : undefined });
  }
  const store = {
    ready: null, refresh, can, getCurrentUser: () => window.VoltixApp.session, normalizeSku, validateSku,
    getProducts: () => products.slice(), getProductById: (id) => products.find((p) => p.id === id),
    getSuppliers: () => suppliers.slice(), getCategories: () => categories.slice(), getSettings: () => settings,
    getSkuConflicts: () => [], getStockStatus: status, getLowStockProducts: () => active().filter((p) => status(p) !== 'in-stock'),
    getMovements, getInventorySummary, getStockByCategory, exportMovements,
    formatCurrency: (value) => data.money(value, settings.currencySymbol || ''),
    addProduct: (input) => write(async () => api.post('/api/products', await productFields(input, true)), (r) => data.product(r.product)),
    updateProduct: (id, input) => write(async () => api.patch('/api/products/' + id, await productFields(input, false)), (r) => data.product(r.product)),
    archiveProduct: (id) => write(() => api.patch('/api/products/' + id, { status: store.getProductById(id).status === 'archived' ? 'active' : 'archived' })),
    deleteProduct: (id) => write(() => api.delete('/api/products/' + id)),
    addSupplier: (input) => write(() => api.post('/api/suppliers', supplierFields(input)), (r) => data.supplier(r.supplier)),
    updateSupplier: (id, input) => write(() => api.patch('/api/suppliers/' + id, supplierFields(input)), (r) => data.supplier(r.supplier)),
    deleteSupplier: (id) => write(() => api.delete('/api/suppliers/' + id)),
    adjustStock: (id, change, reason) => write(() => api.post('/api/inventory/adjustments', { product_id: id, quantity_change: change, reason })),
    initialStock: (id, quantity, reason) => write(() => api.post('/api/inventory/initial', { product_id: id, quantity, reason })),
    receiveDelivery: (lines, supplierId, reference) => write(() => api.post('/api/stock-receipts', { supplier_id: supplierId,
      delivery_reference: reference, items: lines.map((line) => ({ product_id: line.productId, quantity: line.quantity })) })),
    saveCategory: (id, name) => write(() => id ? api.patch('/api/categories/' + id, { name }) : api.post('/api/categories', { name })),
    deleteCategory: (id) => write(() => api.delete('/api/categories/' + id)),
  };
  window.VoltixInventory = store;
  store.ready = window.VoltixApp.ready.then(refresh);
  store.ready.catch(() => {});
  window.addEventListener('voltix:refresh', () => refresh().then(() => window.dispatchEvent(new Event('voltix:data-changed'))).catch(api.showError));
})(window);
