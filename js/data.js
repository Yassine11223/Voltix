(function (window) {
  'use strict';
  const cents = (value = '0') => {
    const text = String(value);
    if (!/^-?\d+(?:\.\d{1,2})?$/.test(text)) throw new Error('Use a decimal value with up to two decimal places.');
    const negative = text.startsWith('-');
    const [whole, part = ''] = text.replace(/^-/, '').split('.');
    return (BigInt(whole) * 100n + BigInt(part.padEnd(2, '0'))) * (negative ? -1n : 1n);
  };
  const decimal = (value) => { const n = BigInt(value); const a = n < 0n ? -n : n; return (n < 0n ? '-' : '') + a / 100n + '.' + String(a % 100n).padStart(2, '0'); };
  const money = (value = '0', symbol = '$') => {
    const n = cents(value); const a = n < 0n ? -n : n;
    return (n < 0n ? '-' : '') + symbol + (a / 100n).toLocaleString('en-US') + '.' + String(a % 100n).padStart(2, '0');
  };
  const sum = (values) => decimal(values.reduce((n, value) => n + cents(value ?? '0'), 0n));
  const roundDivide = (n, d) => (n * 2n + d) / (2n * d);
  const settings = (s) => Object.fromEntries(Object.entries(s).map(([key, value]) => [key.replace(/_([a-z])/g, (_, c) => c.toUpperCase()), value]));
  const supplier = (s) => ({ ...s, code: s.supplier_code, contactPerson: s.contact_person, createdAt: s.created_at });
  const product = (p) => ({ ...p, code: p.product_code, category: p.category_name, supplier: p.supplier_id || '',
    lowStockThreshold: p.low_stock_threshold, createdAt: p.created_at, updatedAt: p.updated_at });
  const movement = (m) => ({ ...m, productId: m.product_id, productName: m.product_name, type: m.movement_type,
    change: m.quantity_change, stockBefore: m.stock_before, stockAfter: m.stock_after, user: m.actor_name, date: m.occurred_at });
  const refund = (r) => ({ ...r, code: r.return_code, date: r.returned_at, saleId: r.sale_id, saleCode: r.sale_code,
    processedById: r.processed_by_id, processedByName: r.processed_by_name, totalRefund: r.total_refund,
    refundMethod: r.refund_method, currencySymbol: r.currency_symbol,
    items: r.items?.map((i) => ({ ...i, saleItemId: i.sale_item_id, name: i.product_name, refundAmount: i.refund_amount })) });
  const sale = (s, version) => ({ ...s, code: s.sale_code, date: s.sold_at, cashierId: s.cashier_id, cashierName: s.cashier_name,
    customerName: s.customer_name, currencySymbol: s.currency_symbol, version,
    discount: { type: s.discount_type, value: s.discount_value, amount: s.discount_amount },
    tax: { rate: s.tax_rate, amount: s.tax_amount }, payment: { method: s.payment_method, amountTendered: s.amount_tendered, change: s.change_due },
    items: s.items?.map((i) => ({ ...i, saleItemId: i.id, productId: i.product_id, name: i.product_name, unitPrice: i.unit_price,
      lineTotal: i.line_total, returnedQty: i.returned_quantity, returnableQty: i.returnable_quantity })), returns: s.returns?.map(refund) });
  const cairoDate = (value = new Date()) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Cairo', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(value));
  const dateTime = (value) => value ? new Date(value).toLocaleString(undefined, { timeZone: 'Africa/Cairo', dateStyle: 'medium', timeStyle: 'short' }) : 'Never';
  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  window.VoltixData = Object.freeze({ cents, decimal, money, sum, roundDivide, settings, supplier, product, movement, sale, refund, cairoDate, dateTime, esc });
})(window);
