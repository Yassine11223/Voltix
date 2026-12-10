(function (window) {
  'use strict';
  const api = window.VoltixAPI, data = window.VoltixData;
  let requests = [], reviewing = false, submitting = false;
  const convert = (r) => ({ ...r, code: r.request_code, type: r.request_type, companyName: r.company_name, contactPerson: r.contact_person,
    productName: r.product_name, category: r.category_name, unitPrice: r.offered_unit_price_egp, expectedDeliveryDate: r.expected_delivery_date,
    submittedAt: r.submitted_at, supplierId: r.supplier_id, reviewedAt: r.reviewed_at, reviewedBy: r.reviewed_by_id });
  const store = {
    TYPES: Object.freeze({ supplier: 'Become a Supplier', products: 'Offer Products' }), today: data.cairoDate,
    async refresh() { requests = (await api.all('/api/supplier-requests')).map(convert); },
    list: () => ({ ok: true, data: requests.slice() }),
    matchingSuppliers: (r) => window.VoltixInventory.getSuppliers().filter((s) => s.name.trim().toLowerCase() === r.companyName.trim().toLowerCase()
      || (s.email && s.email.toLowerCase() === r.email.toLowerCase()) || (s.phone && s.phone.replace(/\D/g, '') === r.phone.replace(/\D/g, ''))),
    async submit(input) {
      if (submitting) return { ok: false, error: 'Submission is already in progress.' };
      submitting = true;
      try {
        const body = { request_type: input.type, company_name: input.companyName, contact_person: input.contactPerson,
          email: input.email, phone: input.phone, address: input.address, notes: input.notes || '' };
        if (input.type === 'products') Object.assign(body, { product_name: input.productName, category_name: input.category,
          quantity: Number(input.quantity), offered_unit_price_egp: data.decimal(data.cents(input.unitPrice)), expected_delivery_date: input.expectedDeliveryDate });
        return { ok: true, data: await api.post('/api/supplier-requests', body, { protect: false, auth: false }) };
      } catch (error) { return { ok: false, error: error.message }; } finally { submitting = false; }
    },
    async review(id, decision, supplierId) {
      if (reviewing) return { ok: false, error: 'Review is already being saved.' };
      reviewing = true;
      try {
        const result = await api.post('/api/supplier-requests/' + id + '/review', { decision, ...(decision === 'Approved' && supplierId ? { supplier_id: supplierId } : {}) });
        try { await Promise.all([store.refresh(), window.VoltixInventory.refresh()]); } catch { api.showError(new Error('Review saved. Reload to see the latest records.')); }
        api.changed(); return { ok: true, data: convert(result.request) };
      } catch (error) { return { ok: false, error: error.message }; } finally { reviewing = false; }
    },
  };
  window.VoltixSupplierRequests = store;
})(window);
