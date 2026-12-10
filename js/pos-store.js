(function (window) {
  'use strict';
  const api = window.VoltixAPI, data = window.VoltixData;
  let products = [], sales = [], returns = [], settings = {}, refreshing, posting = false;
  const details = new Map(), refundDetails = new Map();
  const getSession = () => window.VoltixApp.session;
  const can = (permission) => window.VoltixApp.can(permission);
  async function loadSale(id, receipt = false) {
    const result = await api.request('/api/sales/' + id + (receipt ? '/receipt' : ''), { metadata: true });
    const sale = data.sale(result.data.sale, result.headers.get('X-Sale-Version'));
    if (result.data.store) sale.store = data.settings(result.data.store);
    details.set(id, sale);
    if (!sales.some((record) => record.id === id)) sales.unshift(sale);
    return sale;
  }
  async function loadReturn(id, receipt = false) {
    const result = await api.get('/api/returns/' + id + (receipt ? '/receipt' : ''));
    const record = data.refund(result.return);
    if (result.store) record.store = data.settings(result.store);
    refundDetails.set(id, record); return record;
  }
  async function refresh() {
    if (refreshing) return refreshing;
    refreshing = (async () => {
      const history = /\/(?:sales|returns)\.html$/.test(location.pathname);
      const result = await Promise.all([
        can('product:read') ? api.all('/api/products') : [], api.get('/api/settings'),
        history ? api.all('/api/sales') : [], history ? api.all('/api/returns') : [],
      ]);
      products = result[0].map(data.product); settings = data.settings(result[1].settings);
      sales = result[2].map((s) => data.sale(s)); returns = result[3].map(data.refund);
      for (const id of details.keys()) {
        if (!sales.some((s) => s.id === id) && history) { details.delete(id); continue; }
        await loadSale(id);
      }
    })().finally(() => { refreshing = null; });
    return refreshing;
  }
  const cartKey = () => 'voltix.cart.' + getSession().id;
  const uncertainKey = () => 'voltix.checkoutPending.' + getSession().id;
  const cleanCart = (lines) => Array.isArray(lines) ? lines.filter((l) => /^\d+$/.test(l?.productId) && Number.isSafeInteger(l.quantity) && l.quantity > 0 && l.quantity <= 1e6).map(({ productId, quantity }) => ({ productId, quantity })) : [];
  function getCart() { try { return cleanCart(JSON.parse(sessionStorage.getItem(cartKey()) || '[]')); } catch { return []; } }
  function setCart(lines) { try { sessionStorage.setItem(cartKey(), JSON.stringify(cleanCart(lines))); return true; } catch { return false; } }
  function pendingCheckout(value) {
    try { if (value !== undefined) { if (value) sessionStorage.setItem(uncertainKey(), 'true'); else sessionStorage.removeItem(uncertainKey()); } return sessionStorage.getItem(uncertainKey()) === 'true'; }
    catch { return value === true; }
  }
  function pendingReturn(value) {
    const key = 'voltix.returnPending.' + getSession().id;
    try { if (value !== undefined) { if (value) sessionStorage.setItem(key, 'true'); else sessionStorage.removeItem(key); } return sessionStorage.getItem(key) === 'true'; }
    catch { return value === true; }
  }
  function calcTotals(items, discount = { type: 'none', value: '0' }, taxRate = '14') {
    let subtotal = 0n;
    for (const line of items) {
      if (!Number.isSafeInteger(line.quantity) || line.quantity < 1 || line.quantity > 1e6) throw new Error('Use whole-number quantities from 1 to 1,000,000.');
      subtotal += data.cents(line.unitPrice) * BigInt(line.quantity);
    }
    const type = discount.type || 'none', value = type === 'none' ? 0n : data.cents(discount.value);
    const tax = data.cents(taxRate);
    if (!['none', 'percent', 'fixed'].includes(type) || value < 0n || (type === 'percent' && value > 10000n)
      || (type === 'fixed' && value > subtotal) || tax < 0n || tax > 10000n || subtotal > 100000000000000n) throw new Error('Check discount, tax and sale amounts.');
    const amount = type === 'percent' ? data.roundDivide(subtotal * value, 10000n) : value;
    const taxAmount = data.roundDivide((subtotal - amount) * tax, 10000n);
    return { subtotal: data.decimal(subtotal), discount: { type, value: data.decimal(value), amount: data.decimal(amount) },
      tax: { rate: data.decimal(tax), amount: data.decimal(taxAmount) }, total: data.decimal(subtotal - amount + taxAmount) };
  }
  function calcRefund(sale, productId, quantity) {
    const line = sale.items.find((l) => l.productId === productId), subtotal = data.cents(sale.subtotal);
    if (!line || !Number.isSafeInteger(quantity) || quantity < 1 || quantity > line.quantity) throw new Error('Invalid return quantity.');
    return data.decimal(subtotal ? data.roundDivide(data.cents(line.unitPrice) * BigInt(quantity)
      * (subtotal - data.cents(sale.discount.amount)) * (10000n + data.cents(sale.tax.rate)), subtotal * 10000n) : 0n);
  }
  function calcReturnRefund(sale, items) {
    let balance = data.cents(sale.total) - data.cents(sale.refunded_total || '0');
    const amounts = items.map((i) => { const amount = data.cents(calcRefund(sale, i.productId, i.quantity)); const refund = amount < balance ? amount : balance; balance -= refund; return refund; });
    if (sale.items.every((l) => l.returnableQty === (items.find((i) => i.productId === l.productId)?.quantity || 0))) amounts[amounts.length - 1] += balance;
    return { amounts: amounts.map(data.decimal), totalRefund: data.decimal(amounts.reduce((n, v) => n + v, 0n)) };
  }
  async function post(work, project) {
    if (posting) return { ok: false, error: 'A transaction is already being submitted.' };
    posting = true;
    try {
      const result = await work();
      const record = project(result);
      try { await refresh(); } catch { api.showError(new Error('Transaction saved. Reload to see current balances before another transaction.')); }
      api.changed(); return { ok: true, data: record };
    } catch (error) { return { ok: false, error: error.message, ambiguous: error.ambiguous, code: error.code }; }
    finally { posting = false; }
  }
  const store = {
    ready: null, refresh, getSession, getSettings: () => settings, loadSale, loadReturn,
    getProducts: () => products.filter((p) => p.status === 'active'), getProductById: (id) => products.find((p) => p.id === id),
    getSales: () => sales.map((s) => details.get(s.id) || s), getReturns: () => returns.map((r) => refundDetails.get(r.id) || r),
    visibleSales: (rows) => rows, returnRevision: (sale) => sale.version,
    getCart, setCart, pendingCheckout, pendingReturn, canSeedDemoData: () => false, calcTotals, calcRefund, calcReturnRefund,
    round2: (value) => Number(Number(value || 0).toFixed(2)),
    formatMoney: (value, symbol = settings.currencySymbol || '') => data.money(value ?? '0', symbol), formatDate: data.dateTime, escapeHtml: data.esc,
    checkoutSale: (input) => post(() => {
      const body = { items: input.items.map((l) => ({ product_id: l.productId, quantity: l.quantity })),
        discount_type: input.discount.type, discount_value: input.discount.type === 'none' ? '0.00' : data.decimal(data.cents(input.discount.value)),
        payment_method: input.payment.method, customer_name: input.customerName || '', note: input.note || '' };
      if (input.payment.method === 'cash') body.amount_tendered = data.decimal(data.cents(input.payment.amountTendered));
      return api.post('/api/sales', body);
    }, (r) => data.sale(r.sale)),
    processReturn: (input) => post(async () => {
      const sale = details.get(input.saleId);
      pendingReturn(true);
      try {
      const result = await api.post('/api/returns', { sale_id: input.saleId, refund_method: input.refundMethod, note: input.note || '',
        override_return_window: input.overrideReturnWindow === true,
        items: input.items.map((i) => ({ sale_item_id: sale.items.find((l) => l.productId === i.productId).saleItemId,
          quantity: i.quantity, reason: i.reason, restock: i.restock })) }, { headers: { 'X-Sale-Version': input.expectedRevision } });
      pendingReturn(false); return result;
      } catch (error) { if (!error.ambiguous) pendingReturn(false); throw error; }
    }, (r) => data.refund(r.return)),
    constants: Object.freeze({ DEFAULT_TAX_RATE: 14, MAX_STAFF_DISCOUNT_PERCENT: 10, RETURN_WINDOW_DAYS: 14,
      STAFF_CAN_PROCESS_RETURNS: true, STAFF_SALES_VISIBLE_DAYS: 7, SALES_PAGE_SIZE: 10 }),
  };
  window.VoltixPOSStore = store;
  store.ready = window.VoltixApp.ready.then(refresh); store.ready.catch(() => {});
  window.addEventListener('voltix:refresh', () => refresh().then(() => window.dispatchEvent(new Event('voltix:data-changed'))).catch(api.showError));
})(window);
