window.VoltixAPI.mount(async () => {
  await window.VoltixInventory.ready;
  'use strict';

  const store = window.VoltixInventory;
  const $ = (selector) => document.querySelector(selector);
  const modal = new window.VoltixUI.ModalController($('#modalRoot'));
  let currentPage = 1;
  let pageSize = 10;
  let editingProduct = null;
  let lastTrigger = null;
  let savingProduct = false;

  const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[character]));

  const showToast = (message, type = 'success') => {
    const toast = document.createElement('div');
    toast.className = `toast ${type}`;
    toast.textContent = message;
    $('#toasts').append(toast);
    window.setTimeout(() => toast.remove(), 3200);
  };

  const getSupplierName = (supplierId) => store.getSuppliers().find((item) => item.id === supplierId)?.name || (store.can('supplier:read') ? 'Unassigned' : 'Restricted');

  const stockBadge = (product) => {
    const status = store.getStockStatus(product);
    const label = status === 'in-stock' ? 'In stock' : status === 'low' ? 'Low stock' : 'Out of stock';
    const className = status === 'in-stock' ? 'badge-success' : status === 'low' ? 'badge-warning' : 'badge-danger';
    return `<span class="badge ${className}">${label}</span>`;
  };

  function renderFilters() {
    const categoryValue = $('#categoryFilter').value;
    const supplierValue = $('#supplierFilter').value;
    const categories = store.getCategories().map((c) => c.name).sort();
    $('#categoryFilter').innerHTML = '<option value="">All categories</option>' + categories.map((category) => `<option value="${escapeHtml(category)}">${escapeHtml(category)}</option>`).join('');
    $('#supplierFilter').innerHTML = '<option value="">All suppliers</option>' + store.getSuppliers().map((supplier) => `<option value="${supplier.id}">${escapeHtml(supplier.name)}</option>`).join('');
    $('#categoryFilter').value = categoryValue;
    $('#supplierFilter').value = supplierValue;
  }

  function filteredProducts() {
    const query = $('#search').value.trim().toLowerCase();
    const category = $('#categoryFilter').value;
    const supplier = $('#supplierFilter').value;
    const status = $('#statusFilter').value;
    const sort = $('#sort').value;
    const products = store.getProducts().filter((product) => {
      const searchable = `${product.name} ${product.sku} ${product.category}`.toLowerCase();
      return searchable.includes(query) && (!category || product.category === category) && (!supplier || product.supplier === supplier) && (!status || store.getStockStatus(product) === status);
    });
    products.sort((a, b) => sort === 'price' ? b.price - a.price : sort === 'stock' ? a.stock - b.stock : sort === 'newest' ? new Date(b.createdAt) - new Date(a.createdAt) : a.name.localeCompare(b.name));
    return products;
  }

  function render() {
    renderSkuConflicts();
    const canWrite = store.can('product:write');
    const canDelete = store.can('product:delete');
    $('#addProductBtn').hidden = !canWrite;
    $('[data-product-actions]').hidden = !canWrite;
    $('#readOnlyNote').hidden = canWrite;
    $('#supplierFilter').hidden = !store.can('supplier:read');
    const products = filteredProducts();
    const totalPages = Math.max(1, Math.ceil(products.length / pageSize));
    currentPage = Math.min(currentPage, totalPages);
    const start = (currentPage - 1) * pageSize;
    const visible = products.slice(start, start + pageSize);

    $('#productRows').innerHTML = visible.length ? visible.map((product) => `
      <tr><td class="subtle">${escapeHtml(product.code)}</td><td><div class="product-name">${escapeHtml(product.name)}</div><div class="subtle">${escapeHtml(product.sku)}</div></td><td>${escapeHtml(product.category)}</td><td>${escapeHtml(getSupplierName(product.supplier))}</td><td>${escapeHtml(store.formatCurrency(product.price))}</td><td><strong>${product.stock}</strong> ${stockBadge(product)}</td>${canWrite ? `<td><div class="row-actions"><button class="icon-btn" type="button" data-action="edit" data-id="${product.id}">Edit</button><button class="icon-btn" type="button" data-action="archive" data-id="${product.id}">${product.status === 'archived' ? 'Restore' : 'Archive'}</button>${canDelete ? `<button class="icon-btn" type="button" data-action="delete" data-id="${product.id}">Delete</button>` : ''}</div></td>` : ''}</tr>`).join('') : `<tr><td colspan="${canWrite ? 7 : 6}"><div class="empty"><h3>No products found</h3><p>Try adjusting your filters${canWrite ? ' or add a new product' : ''}.</p>${canWrite ? '<button class="btn btn-primary" type="button" id="emptyAdd">Add product</button>' : ''}</div></td></tr>`;

    $('#pagination').innerHTML = `<span>Showing ${products.length ? start + 1 : 0}-${Math.min(start + pageSize, products.length)} of ${products.length}</span><div class="pagination-controls"><select id="pageSize" aria-label="Page size"><option value="10" ${pageSize === 10 ? 'selected' : ''}>10</option><option value="25" ${pageSize === 25 ? 'selected' : ''}>25</option><option value="50" ${pageSize === 50 ? 'selected' : ''}>50</option></select><button type="button" id="prev" aria-label="Previous page" ${currentPage === 1 ? 'disabled' : ''}>Prev</button><span>Page ${currentPage} of ${totalPages}</span><button type="button" id="next" aria-label="Next page" ${currentPage === totalPages ? 'disabled' : ''}>Next</button></div>`;

    const allProducts = store.getProducts();
    $('#stats').innerHTML = `<div class="stat-card"><span class="label">Total products</span><strong>${allProducts.filter((product) => product.status === 'active').length}</strong><span class="trend">Catalog items</span></div><div class="stat-card"><span class="label">Total stock units</span><strong>${allProducts.reduce((sum, product) => sum + product.stock, 0).toLocaleString()}</strong><span class="trend">Across all SKUs</span></div><div class="stat-card"><span class="label">Low stock</span><strong>${store.getLowStockProducts().filter((product) => product.stock > 0).length}</strong><span class="trend">Needs attention</span></div><div class="stat-card"><span class="label">Inventory value</span><strong>${escapeHtml(store.formatCurrency(window.VoltixData.sum(allProducts.filter((product) => product.status === 'active').map((product) => window.VoltixData.decimal(window.VoltixData.cents(product.cost || '0') * BigInt(product.stock))))))}</strong><span class="trend">At cost</span></div>`;
    document.querySelector('#stats .stat-card:last-child')?.toggleAttribute('hidden', !store.can('product:write'));
  }

  function renderSkuConflicts() {
    const banner = $('#skuConflictBanner');
    const conflicts = store.getSkuConflicts();
    if (!conflicts.length) { banner.hidden = true; banner.replaceChildren(); return; }
    const canWrite = store.can('product:write');
    banner.hidden = false;
    banner.innerHTML = `<strong>Duplicate SKUs need attention</strong><p>These existing records share a normalized SKU. No records were changed; edit one of the products to resolve each conflict.</p>${conflicts.map((conflict) => `<div class="sku-conflict-group"><strong>SKU ${escapeHtml(conflict.sku)}</strong><ul>${conflict.products.map((product) => `<li><span>${escapeHtml(product.id)} · ${escapeHtml(product.name)}</span>${canWrite ? `<button class="btn btn-quiet" type="button" data-conflict-edit="${escapeHtml(product.id)}">Edit</button>` : ''}</li>`).join('')}</ul></div>`).join('')}`;
  }

  function closeModal() {
    modal.close();
    editingProduct = null;
    if (lastTrigger) lastTrigger.focus();
  }

  function openProductModal(product = null, trigger = null) {
    if (!store.can('product:write')) return;
    editingProduct = product;
    lastTrigger = trigger;
    const categories = store.getCategories().map((c) => c.name).sort();
    modal.open(`<div class="modal-backdrop" id="productBackdrop"><form class="modal" id="productForm" role="dialog" aria-modal="true" aria-labelledby="productModalTitle"><div class="modal-header"><h2 id="productModalTitle">${product ? 'Edit product' : 'Add product'}</h2><button class="close touch-target" type="button" data-close aria-label="Close dialog">X</button></div><div class="modal-body"><div class="form-grid"><div class="field"><label for="fName">Product name</label><input id="fName" required value="${escapeHtml(product?.name)}"><span class="error" data-error="name"></span></div><div class="field"><label for="fSku">SKU</label><input id="fSku" required value="${escapeHtml(product?.sku)}" aria-invalid="false" aria-describedby="fSkuError"><span class="error" id="fSkuError" data-error="sku"></span></div><div class="field"><label for="fCategory">Category</label><input id="fCategory" list="categoryList" required value="${escapeHtml(product?.category)}"><datalist id="categoryList">${categories.map((category) => `<option value="${escapeHtml(category)}">`).join('')}</datalist><span class="error" data-error="category"></span></div><div class="field"><label for="fSupplier">Supplier</label><select id="fSupplier"><option value="">Select supplier</option>${store.getSuppliers().map((supplier) => `<option value="${supplier.id}" ${product?.supplier === supplier.id ? 'selected' : ''}>${escapeHtml(supplier.name)}</option>`).join('')}</select></div><div class="field"><label for="fPrice">Selling price</label><input id="fPrice" type="number" min="0.01" step="0.01" required value="${product?.price ?? ''}"><span class="error" data-error="price"></span></div><div class="field"><label for="fCost">Cost</label><input id="fCost" type="number" min="0" step="0.01" value="${product?.cost ?? ''}"><span class="error" data-error="cost"></span></div>${product ? '' : '<div class="field"><label for="fStock">Initial stock</label><input id="fStock" type="number" min="0" step="1" value="0"><span class="error" data-error="stock"></span></div>'}<div class="field"><label for="fThreshold">Low-stock threshold</label><input id="fThreshold" type="number" min="0" step="1" value="${product?.lowStockThreshold ?? store.getSettings().lowStockThreshold ?? 5}"><span class="error" data-error="threshold"></span></div><div class="field full"><label for="fDescription">Description <span class="hint">Optional</span></label><textarea id="fDescription">${escapeHtml(product?.description)}</textarea></div></div></div><div class="modal-footer"><button class="btn btn-secondary" type="button" data-close>Cancel</button><button class="btn btn-primary" type="submit">${product ? 'Save changes' : 'Add product'}</button></div></form></div>`, trigger);
    $('#fName').focus();
    $('#productForm').addEventListener('submit', saveProduct);
    $('#fSku').addEventListener('input', () => setSkuError(''));
    $('#fSku').addEventListener('blur', () => setSkuError(store.validateSku($('#fSku').value, editingProduct?.id || '')));
    $('#productBackdrop').addEventListener('click', async (event) => { if (event.target.id === 'productBackdrop' || event.target.matches('[data-close]')) closeModal(); });
  }

  function setSkuError(message) {
    const field = $('#fSku');
    const error = $('#fSkuError');
    if (!field || !error) return;
    error.textContent = message || '';
    field.setAttribute('aria-invalid', String(Boolean(message)));
    field.setAttribute('aria-describedby', 'fSkuError');
  }

  async function saveProduct(event) {
    event.preventDefault();
    if (!store.can('product:write') || savingProduct) return;
    savingProduct = true;
    const submitButton = $('#productForm button[type="submit"]');
    if (submitButton) submitButton.disabled = true;
    const isEditing = Boolean(editingProduct);
    const data = { name: $('#fName').value.trim(), sku: $('#fSku').value.trim(), category: $('#fCategory').value.trim(), supplier: $('#fSupplier').value, price: $('#fPrice').value, cost: $('#fCost').value, stock: isEditing ? editingProduct.stock : $('#fStock').value, lowStockThreshold: $('#fThreshold').value, description: $('#fDescription').value };
    const result = isEditing ? await store.updateProduct(editingProduct.id, data) : await store.addProduct(data);
    if (!result.ok) {
      if (String(result.error || '').toLowerCase().includes('sku')) { setSkuError(result.error); $('#fSku').focus(); }
      else showToast(result.error, 'error');
      savingProduct = false;
      if (submitButton) submitButton.disabled = false;
      return;
    }
    closeModal(); renderFilters(); render(); showToast(isEditing ? 'Product updated' : 'Product added');
    savingProduct = false;
  }

  function confirmProductAction(action, product, trigger) {
    const permission = action === 'delete' ? 'product:delete' : 'product:write';
    if (!store.can(permission)) return;
    lastTrigger = trigger;
    modal.open(`<div class="modal-backdrop" id="confirmBackdrop"><div class="modal" role="dialog" aria-modal="true" aria-labelledby="confirmTitle"><div class="modal-header"><h2 id="confirmTitle">${action === 'delete' ? 'Delete product' : product.status === 'archived' ? 'Restore product' : 'Archive product'}</h2><button class="close touch-target" type="button" data-close aria-label="Close dialog">X</button></div><div class="modal-body"><p>Are you sure you want to ${action} <strong>${escapeHtml(product.name)}</strong>?</p><p class="hint">${action === 'delete' ? 'Archiving is safer when sales history exists.' : 'Archived products remain in the catalog and can be restored later.'}</p></div><div class="modal-footer"><button class="btn btn-secondary" type="button" data-close>Cancel</button><button class="btn ${action === 'delete' ? 'btn-danger' : 'btn-primary'}" type="button" id="confirmAction">${action[0].toUpperCase() + action.slice(1)}</button></div></div></div>`, trigger);
    $('#confirmBackdrop').addEventListener('click', async (event) => {
      if (event.target.id === 'confirmBackdrop' || event.target.matches('[data-close]')) closeModal();
      if (event.target.id === 'confirmAction') { if (!store.can(permission)) return; const result = action === 'delete' ? await store.deleteProduct(product.id) : await store.archiveProduct(product.id); if (!result.ok) { showToast(result.error, 'error'); return; } closeModal(); render(); showToast(`Product ${action}d`); }
    });
    $('#confirmAction').focus();
  }

  function manageCategories(trigger) {
    if (!store.can('product:write')) return;
    const categories = store.getCategories();
    modal.open(`<div class="modal-backdrop" id="categoryBackdrop"><form class="modal" id="categoryForm" role="dialog" aria-modal="true" aria-labelledby="categoryTitle"><div class="modal-header"><h2 id="categoryTitle">Manage categories</h2><button class="close touch-target" type="button" data-close aria-label="Close dialog">X</button></div><div class="modal-body"><div class="field"><label for="categoryId">Category</label><select id="categoryId"><option value="">New category</option>${categories.map((c) => `<option value="${c.id}">${escapeHtml(c.name)}</option>`).join('')}</select></div><div class="field"><label for="categoryName">Name</label><input id="categoryName" maxlength="80" required></div><p class="hint">Categories referenced by products cannot be deleted.</p><p class="error" id="categoryError" role="alert"></p></div><div class="modal-footer"><button class="btn btn-secondary" type="button" data-close>Cancel</button><button class="btn btn-danger" id="deleteCategory" type="button">Delete selected</button><button class="btn btn-primary" type="submit">Save category</button></div></form></div>`, trigger);
    $('#categoryId').addEventListener('change', () => { $('#categoryName').value = categories.find((c) => c.id === $('#categoryId').value)?.name || ''; });
    $('#categoryBackdrop').addEventListener('click', (event) => { if (event.target.id === 'categoryBackdrop' || event.target.matches('[data-close]')) modal.close(); });
    $('#categoryForm').addEventListener('submit', async (event) => {
      event.preventDefault(); const result = await store.saveCategory($('#categoryId').value, $('#categoryName').value.trim());
      if (!result.ok) { $('#categoryError').textContent = result.error; return; }
      modal.close(); renderFilters(); render(); showToast('Category saved');
    });
    $('#deleteCategory').addEventListener('click', async () => {
      const id = $('#categoryId').value; if (!id) { $('#categoryError').textContent = 'Choose a category first.'; return; }
      if (!window.confirm('Delete this category?')) return;
      const result = await store.deleteCategory(id);
      if (!result.ok) { $('#categoryError').textContent = result.error; return; }
      modal.close(); renderFilters(); render(); showToast('Category deleted');
    });
  }

  {
    const user = window.VoltixUI.renderShell('products');
    if (!user) return;
    renderFilters(); render();
    const exportButton = document.createElement('button'); exportButton.type = 'button'; exportButton.id = 'exportProducts'; exportButton.className = 'btn btn-secondary'; exportButton.textContent = 'Export CSV';
    $('#addProductBtn').after(exportButton);
    exportButton.addEventListener('click', (event) => window.VoltixAPI.busy(event.currentTarget, async () => {
      const category = store.getCategories().find((c) => c.name === $('#categoryFilter').value);
      try { await window.VoltixAPI.download('/api/products/export', { q: $('#search').value, category_id: category?.id, supplier_id: $('#supplierFilter').value, stock_status: $('#statusFilter').value }); }
      catch (error) { showToast(error.message, 'error'); }
    }));
    if (store.can('product:write')) { const button = document.createElement('button'); button.type = 'button'; button.id = 'manageCategories'; button.className = 'btn btn-secondary'; button.textContent = 'Categories'; exportButton.after(button); button.addEventListener('click', () => manageCategories(button)); }
    ['categoryFilter', 'supplierFilter', 'statusFilter', 'sort'].forEach((id) => $(`#${id}`).addEventListener('change', () => { currentPage = 1; render(); }));
    let searchTimer; $('#search').addEventListener('input', () => { window.clearTimeout(searchTimer); searchTimer = window.setTimeout(() => { currentPage = 1; render(); }, 250); });
    $('#resetBtn').addEventListener('click', () => { $('#search').value = ''; $('#categoryFilter').value = ''; $('#supplierFilter').value = ''; $('#statusFilter').value = ''; $('#sort').value = 'name'; currentPage = 1; render(); });
    $('#addProductBtn').addEventListener('click', async (event) => { if (store.can('product:write')) openProductModal(null, event.currentTarget); });
    document.addEventListener('click', async (event) => { const conflictEdit = event.target.closest('[data-conflict-edit]'); if (conflictEdit && store.can('product:write')) { openProductModal(store.getProductById(conflictEdit.dataset.conflictEdit), conflictEdit); return; } const button = event.target.closest('[data-action]'); if (button) { const product = store.getProductById(button.dataset.id); if (!store.can('product:write')) return; if (button.dataset.action === 'edit') openProductModal(product, button); if (button.dataset.action === 'archive') confirmProductAction('archive', product, button); if (button.dataset.action === 'delete' && store.can('product:delete')) confirmProductAction('delete', product, button); } if (event.target.id === 'emptyAdd' && store.can('product:write')) openProductModal(null, event.target); if (event.target.id === 'prev') { currentPage -= 1; render(); } if (event.target.id === 'next') { currentPage += 1; render(); } });
    $('#pagination').addEventListener('change', (event) => { if (event.target.id === 'pageSize') { pageSize = Number(event.target.value); currentPage = 1; render(); } });
    window.addEventListener('voltix:data-changed', () => { renderFilters(); render(); });
  }
});
