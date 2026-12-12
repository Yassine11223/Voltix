'use strict';
// No packages: drive the installed Chromium browser through its DevTools protocol.
// Invoked by frontend.php with disposable-target proof and ephemeral secrets on stdin.
const fs = require('node:fs');
const path = require('node:path');
const { spawn } = require('node:child_process');
const vm = require('node:vm');
let checks = 0, stage = 'startup', browser, connection;
const delay = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
function expect(condition, label) { if (!condition) throw new Error('FAIL: ' + label); checks++; }
class Protocol {
  constructor(url) {
    this.pending = new Map(); this.next = 0; this.events = [];
    this.socket = new WebSocket(url);
    this.ready = new Promise((resolve, reject) => { this.socket.onopen = resolve; this.socket.onerror = () => reject(new Error('Browser connection failed.')); });
    this.socket.onmessage = ({ data }) => {
      const message = JSON.parse(data);
      if (message.id) { const call = this.pending.get(message.id); this.pending.delete(message.id); if (!call) return; clearTimeout(call.timer); message.error ? call.reject(new Error('Browser protocol failed: ' + call.method)) : call.resolve(message.result); }
      else {
        this.events.push(message);
        if (message.method === 'Page.javascriptDialogOpening') this.send('Page.handleJavaScriptDialog', { accept: true }, message.sessionId).catch(() => {});
      }
    };
  }
  async send(method, params = {}, sessionId) {
    await this.ready;
    return new Promise((resolve, reject) => {
      const id = ++this.next;
      const timer = setTimeout(() => { this.pending.delete(id); reject(new Error('Browser protocol timed out: ' + method)); }, 20000);
      this.pending.set(id, { resolve, reject, timer, method }); this.socket.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
    });
  }
}
class Tab {
  constructor(session) { this.session = session; }
  async evaluate(expression) {
    const result = await connection.send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }, this.session);
    if (result.exceptionDetails) throw new Error('Browser evaluation failed: ' + (result.exceptionDetails.exception?.description?.split('\n')[0] || result.exceptionDetails.text));
    return result.result.value;
  }
  async wait(expression, label) {
    for (let attempt = 0; attempt < 150; attempt++) { try { if (await this.evaluate(expression)) return; } catch {} await delay(100); }
    const feedback = await this.evaluate("document.getElementById('api-feedback')?.textContent || ''").catch(() => '');
    throw new Error('Timed out: ' + label + (feedback ? ' (' + feedback + ')' : ''));
  }
  async goto(resource) {
    await this.evaluate("if(document.body) document.body.dataset.ready = ''").catch(() => {});
    await connection.send('Page.navigate', { url: configuration.base + resource }, this.session);
    await this.wait("(document.body?.dataset.ready === 'true' && document.body.getAttribute('aria-busy') !== 'true') || document.body?.dataset.ready === 'error'", 'page initialization ' + resource);
    expect(await this.evaluate("document.body.dataset.ready === 'true'"), 'page initialized ' + resource);
  }
  async fill(selector, value) {
    await this.evaluate(`(() => { const element = document.querySelector(${JSON.stringify(selector)}); if (!element) throw new Error('Missing input'); element.focus(); element.value = ${JSON.stringify(value)}; element.dispatchEvent(new Event('input', {bubbles:true})); element.dispatchEvent(new Event('change', {bubbles:true})); })()`);
  }
  async click(selector) {
    await this.wait(`(() => { const element = document.querySelector(${JSON.stringify(selector)}); return element && !element.disabled; })()`, 'enabled control ' + selector);
    await this.evaluate(`(() => { const element = document.querySelector(${JSON.stringify(selector)}); if (!element || element.disabled) throw new Error('Missing or disabled control'); element.focus(); element.click(); })()`);
  }
  async submit(selector) { await this.evaluate(`document.querySelector(${JSON.stringify(selector)}).requestSubmit()`); }
  async login(email, password) {
    await this.goto('/index.html'); await this.fill('#email', email); await this.fill('#password', password); await this.submit('#login-form');
    await this.wait("location.pathname === '/pages/dashboard.html' && document.body.dataset.ready === 'true'", 'server login and Dashboard');
    expect(await this.evaluate("!document.getElementById('app-shell').hidden"), 'authorized workspace revealed');
  }
  async api(expression) { return this.evaluate('(async () => (' + expression + '))()'); }
}
let configuration;
(async () => {
  let input = ''; for await (const chunk of process.stdin) input += chunk;
  configuration = JSON.parse(input);
  expect(new URL(configuration.base).hostname === '127.0.0.1' && /^voltix-foundation-[a-f0-9]{32}$/.test(path.basename(configuration.cluster)), 'disposable-only browser target');
  expect(fs.existsSync(path.join(configuration.cluster, 'data', 'PG_VERSION')), 'disposable cluster directory exists');
  const sandbox = { window: {}, Intl, Date }; vm.runInNewContext(fs.readFileSync('js/data.js', 'utf8'), sandbox);
  const exact = sandbox.window.VoltixData;
  expect(exact.decimal(exact.cents('999999999999.99')) === '999999999999.99', 'large exact decimal round trip');
  expect(exact.sum(['0.10','0.20']) === '0.30', 'decimal addition avoids float error');
  expect(exact.money('-12.50', 'EGP ') === '-EGP 12.50', 'signed recorded-currency formatting');
  expect(exact.cairoDate('2026-01-01T22:30:00Z') === '2026-01-02', 'Cairo store date boundary');
  expect(exact.sale({ id: '9223372036854775807', sale_code: 'S-900', items: [] }).id === '9223372036854775807', 'database IDs stay strings');
  expect(!exact.esc('<img src=x onerror=alert(1)>').includes('<'), 'database text escaped');
  const browserPath = [process.env.VOLTIX_BROWSER_PATH, 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe'].find((file) => file && fs.existsSync(file));
  if (!browserPath) throw new Error('Installed Chrome/Edge browser not found; no browser checks were executed.');
  const profile = path.join(configuration.cluster, 'browser-profile');
  browser = spawn(browserPath, ['--headless=new', '--remote-debugging-address=127.0.0.1', '--remote-debugging-port=0', '--user-data-dir=' + profile,
    '--no-first-run', '--no-default-browser-check', '--disable-background-networking', '--disable-sync', '--disable-extensions', 'about:blank'], { windowsHide: true, stdio: 'ignore' });
  const activePort = path.join(profile, 'DevToolsActivePort');
  for (let attempt = 0; attempt < 150 && !fs.existsSync(activePort); attempt++) await delay(100);
  expect(fs.existsSync(activePort), 'installed headless browser started');
  const [port, socketPath] = fs.readFileSync(activePort, 'utf8').trim().split(/\r?\n/);
  connection = new Protocol('ws://127.0.0.1:' + port + socketPath); await connection.ready;
  const downloads = path.join(configuration.cluster, 'downloads'); fs.mkdirSync(downloads, { recursive: true });
  await connection.send('Browser.setDownloadBehavior', { behavior: 'allow', downloadPath: downloads });
  async function newTab() {
    const { browserContextId } = await connection.send('Target.createBrowserContext');
    await connection.send('Browser.setDownloadBehavior', { behavior: 'allow', downloadPath: downloads, browserContextId });
    const { targetId } = await connection.send('Target.createTarget', { url: 'about:blank', browserContextId });
    const { sessionId } = await connection.send('Target.attachToTarget', { targetId, flatten: true });
    for (const method of ['Page.enable', 'Runtime.enable', 'Network.enable']) await connection.send(method, {}, sessionId);
    return new Tab(sessionId);
  }
  const admin = await newTab(), staff = await newTab(), publicTab = await newTab();
  stage = 'Admin authentication and page initialization';
  await admin.login(configuration.adminEmail, configuration.adminPassword);
  for (const page of ['products','inventory','suppliers','pos','sales','returns','reports','users','settings']) await admin.goto('/pages/' + page + '.html');
  expect(await admin.evaluate("document.getElementById('btn-export-backup').disabled && document.getElementById('btn-reset-demo').disabled"), 'unsupported database utilities disabled');
  console.log('Browser: Admin login and all ten workspace pages initialized.');

  stage = 'real API pagination and complete-list sorting';
  let requestStart = connection.events.length;
  await admin.goto('/pages/products.html');
  const requested = () => connection.events.slice(requestStart).filter((event) => event.sessionId === admin.session
    && event.method === 'Network.requestWillBeSent').map((event) => new URL(event.params.request.url).pathname);
  expect(requested().filter((url) => url === '/api/auth/me').length === 1, 'Products checks identity once on navigation');
  expect(!requested().includes('/api/inventory/summary'), 'Products does not load an unused inventory summary');
  requestStart = connection.events.length;
  await admin.api("Promise.all([window.VoltixAPI.get('/api/categories'),window.VoltixAPI.get('/api/categories')]).then(()=>true)");
  expect(requested().filter((url) => url === '/api/categories').length === 1, 'concurrent identical browser GETs share one HTTP request');
  await admin.api("window.VoltixAPI.get('/api/categories').then(()=>true)");
  expect(requested().filter((url) => url === '/api/categories').length === 2, 'later browser GET fetches fresh data');
  await admin.fill('#search', 'BROWSER-PAGE-'); await delay(350);
  expect(await admin.evaluate("document.getElementById('pagination').textContent.includes('of 101') && document.querySelectorAll('#productRows tr').length === 10"), 'complete 101-product dataset paginated in the UI');
  expect(connection.events.some((e) => e.sessionId === admin.session && e.method === 'Network.requestWillBeSent' && e.params.request.url.includes('/api/products?page=2&per_page=100')), 'second real backend product page retrieved');
  await admin.click('#next'); expect(await admin.evaluate("document.getElementById('productRows').textContent.includes('Pagination product 011')"), 'next UI page follows complete catalog ordering');
  await admin.goto('/pages/settings.html');

  stage = 'server settings and employee creation through forms';
  await admin.fill('#setting-tax-rate', '7.50'); await admin.fill('#setting-currency-symbol', 'EGP ');
  await admin.evaluate("document.getElementById('setting-auto-print').checked=false");
  await admin.click('#btn-save-settings');
  await admin.wait("document.getElementById('toast-container').textContent.includes('saved')", 'save settings');
  expect(await admin.api("window.VoltixAPI.get('/api/settings').then(r=>r.settings.tax_rate === '7.50' && r.settings.currency_symbol.trim() === 'EGP')"), 'settings persisted in PostgreSQL');
  await admin.goto('/pages/users.html'); await admin.click('#btn-add-user');
  await admin.fill('#form-name', 'Frontend Staff'); await admin.fill('#form-employee-id', 'FRONTEND-STAFF');
  await admin.fill('#form-email', configuration.staffEmail); await admin.fill('#form-password', configuration.staffPassword); await admin.submit('#user-form');
  await admin.wait("document.getElementById('user-modal').hidden && document.getElementById('users-table-body').textContent.includes('Frontend Staff')", 'create employee');
  expect(await admin.evaluate("localStorage.getItem('voltix.users') === null"), 'no employee records or passwords saved in localStorage');

  stage = 'supplier, category and product forms';
  await admin.goto('/pages/suppliers.html'); await admin.click('#addBtn'); await admin.fill('#supplierName', 'Frontend Supply');
  await admin.fill('#supplierContact', 'Browser Contact'); await admin.fill('#supplierEmail', 'frontend-supply@voltix.test'); await admin.fill('#supplierPhone', '+201001234567');
  await admin.submit('#supplierForm'); await admin.wait("!document.getElementById('supplierForm') && document.getElementById('rows').textContent.includes('Frontend Supply')", 'create supplier');
  const supplierId = await admin.evaluate("window.VoltixInventory.getSuppliers().find(s=>s.name==='Frontend Supply').id");
  await admin.goto('/pages/products.html'); await admin.click('#manageCategories'); await admin.fill('#categoryName', 'Frontend Components'); await admin.submit('#categoryForm');
  await admin.wait("!document.getElementById('categoryForm')", 'create category');
  const productName = 'Frontend <img src=x onerror=window.__xss=true> Cable';
  async function createProduct(name, sku, price) {
    await admin.click('#addProductBtn'); await admin.fill('#fName', name); await admin.fill('#fSku', sku); await admin.fill('#fCategory', 'Frontend Components');
    await admin.fill('#fSupplier', supplierId); await admin.fill('#fPrice', price); await admin.fill('#fCost', '12.50'); await admin.fill('#fStock', '0'); await admin.fill('#fThreshold', '3');
    await admin.submit('#productForm'); await admin.wait("!document.getElementById('productForm')", 'create product');
  }
  await createProduct(productName, 'FRONTEND-CABLE', '25.00'); await createProduct('Frontend Adapter', 'FRONTEND-ADAPTER', '15.00');
  const productId = await admin.evaluate("window.VoltixInventory.getProducts().find(p=>p.sku==='FRONTEND-CABLE').id");
  const secondId = await admin.evaluate("window.VoltixInventory.getProducts().find(p=>p.sku==='FRONTEND-ADAPTER').id");
  await admin.fill('#search', 'FRONTEND-CABLE'); await delay(350);
  expect(await admin.evaluate("document.getElementById('productRows').textContent.includes('Frontend <img') && !document.getElementById('productRows').querySelector('img') && !window.__xss"), 'untrusted product name rendered as text');
  await admin.click('#addProductBtn'); await admin.fill('#fName', 'Duplicate'); await admin.fill('#fSku', 'FRONTEND-CABLE'); await admin.fill('#fCategory', 'Frontend Components'); await admin.fill('#fPrice', '1.00');
  await admin.submit('#productForm'); await admin.wait("document.getElementById('fSkuError').textContent.length > 0", 'duplicate SKU feedback');
  await admin.click('#productForm [data-close]');
  await admin.click('#exportProducts'); await delay(300);
  expect(fs.readdirSync(downloads).some((name) => name.includes('products')), 'authorized product CSV downloaded');

  stage = 'product editing, archive/restore and unused-record deletion';
  await admin.click(`[data-action="edit"][data-id="${productId}"]`); await admin.fill('#fDescription', 'Persisted browser edit');
  expect(await admin.evaluate("!document.getElementById('fStock')"), 'product edit cannot overwrite ledger stock');
  await admin.submit('#productForm'); await admin.wait("!document.getElementById('productForm')", 'product edit saved');
  expect(await admin.api(`window.VoltixAPI.get('/api/products/${productId}').then(r=>r.product.description==='Persisted browser edit' && r.product.stock===0)`), 'edited metadata persisted without stock rewrite');
  for (const target of ['archived','active']) {
    await admin.click(`[data-action="archive"][data-id="${productId}"]`); await admin.click('#confirmAction');
    await admin.wait(`window.VoltixInventory.getProductById(${JSON.stringify(productId)})?.status === ${JSON.stringify(target)}`, 'product ' + target);
  }
  await admin.fill('#search', 'FRONTEND-DISPOSABLE'); await delay(350);
  await createProduct('Frontend disposable product', 'FRONTEND-DISPOSABLE', '1.00');
  const unusedId = await admin.evaluate("window.VoltixInventory.getProducts().find(p=>p.sku==='FRONTEND-DISPOSABLE').id");
  await admin.click(`[data-action="delete"][data-id="${unusedId}"]`); await admin.click('#confirmAction');
  await admin.wait(`!window.VoltixInventory.getProductById(${JSON.stringify(unusedId)})`, 'unused product deleted');
  expect(await admin.api(`window.VoltixAPI.get('/api/products/${unusedId}').then(()=>false).catch(e=>e.status===404)`), 'supported product deletion persisted');
  await admin.click('#manageCategories'); await admin.fill('#categoryName', 'Frontend unused category'); await admin.submit('#categoryForm');
  await admin.wait("!document.getElementById('categoryForm')", 'temporary category created');
  const unusedCategoryId = await admin.evaluate("window.VoltixInventory.getCategories().find(c=>c.name==='Frontend unused category').id");
  await admin.click('#manageCategories'); await admin.fill('#categoryId', unusedCategoryId); await admin.fill('#categoryName', 'Frontend renamed category'); await admin.submit('#categoryForm');
  await admin.wait("!document.getElementById('categoryForm')", 'category renamed');
  expect(await admin.evaluate(`window.VoltixInventory.getCategories().find(c=>c.id===${JSON.stringify(unusedCategoryId)}).name==='Frontend renamed category'`), 'category update uses database ID');
  await admin.click('#manageCategories'); await admin.fill('#categoryId', unusedCategoryId); await admin.click('#deleteCategory');
  await admin.wait("!document.getElementById('categoryForm')", 'unused category deleted');

  stage = 'supplier editing, activation and deletion constraints';
  await admin.goto('/pages/suppliers.html'); await admin.fill('#search', 'Frontend Supply'); await admin.click(`[data-edit="${supplierId}"]`);
  await admin.fill('#supplierAddress', 'Frontend Cairo warehouse'); await admin.submit('#supplierForm'); await admin.wait("!document.getElementById('supplierForm')", 'supplier edited');
  for (const target of ['inactive','active']) {
    await admin.click(`[data-toggle="${supplierId}"]`); await admin.wait(`window.VoltixInventory.getSuppliers().find(s=>s.id===${JSON.stringify(supplierId)})?.status===${JSON.stringify(target)}`, 'supplier ' + target);
  }
  expect(await admin.api(`window.VoltixAPI.get('/api/suppliers/${supplierId}').then(r=>r.supplier.contact_person==='Browser Contact' && r.supplier.address==='Frontend Cairo warehouse')`), 'status changes retain supplier contact fields');
  await admin.click(`[data-delete="${supplierId}"]`); await admin.wait("document.querySelector('#toasts .error')?.textContent.length > 0", 'referenced supplier deletion rejected');
  expect(await admin.api(`window.VoltixAPI.get('/api/suppliers/${supplierId}').then(r=>r.supplier.status==='active')`), 'supplier audit references preserved');

  stage = 'multi-line physical receiving';
  await admin.goto('/pages/inventory.html'); await admin.click('#receiveBtn'); await admin.fill('#deliverySupplier', supplierId); await admin.fill('#deliveryRef', 'FRONTEND-DELIVERY');
  await admin.fill('[data-line="0"]', productId); await admin.fill('[data-quantity="0"]', '10'); await admin.click('#addLine');
  await admin.fill('[data-line="1"]', secondId); await admin.fill('[data-quantity="1"]', '4');
  await admin.api("window.VoltixInventory.refresh().then(()=>window.dispatchEvent(new Event('voltix:data-changed')))");
  expect(await admin.evaluate("document.querySelectorAll('[data-line]').length===2 && document.getElementById('deliveryRef').value==='FRONTEND-DELIVERY' && document.querySelector('[data-quantity=\"1\"]').value==='4'"), 'background refresh preserves unsaved multi-line receipt');
  await admin.click('#confirmDelivery');
  await admin.wait(`window.VoltixInventory.getProductById(${JSON.stringify(productId)})?.stock === 10`, 'receive stock');
  expect(await admin.api(`window.VoltixAPI.get('/api/products/${productId}').then(r=>r.product.stock===10)`), 'receiving persisted exact stock');
  await admin.click('#receiptHistory'); await admin.wait("document.getElementById('receiptsContent')?.textContent.includes('FRONTEND-DELIVERY')", 'stock receipt history'); await admin.click('#receiptsBackdrop [data-close]');
  await admin.click('[data-tab="history"]'); await admin.fill('#movementProduct', productId); await admin.fill('#movementType', 'receive');
  const receiveReference = await admin.api(`window.VoltixAPI.all('/api/stock-movements',{product_id:${JSON.stringify(productId)},movement_type:'receive'}).then(r=>r[0].reference)`);
  await admin.api("window.VoltixInventory.refresh().then(()=>window.dispatchEvent(new Event('voltix:data-changed')))");
  const auditState = await admin.evaluate(`({reference:document.getElementById('movementRows').textContent.includes(${JSON.stringify(receiveReference)}),rows:document.querySelectorAll('#movementRows tr').length,matching:window.VoltixInventory.getMovements({productId:${JSON.stringify(productId)},type:'receive'}).length})`);
  expect(auditState.reference && auditState.rows===1, 'movement history filters actual receiving audit (rows=' + auditState.rows + ', matching=' + auditState.matching + ')');
  await admin.click('#exportCsv'); await delay(250);
  expect(fs.readdirSync(downloads).some((name) => name.includes('stock-movements')), 'movement CSV uses PHP export');
  console.log('Browser: settings, employee, supplier, categories, products and multi-line receiving persisted.');

  stage = 'Staff login, permissions and POS';
  await staff.login(configuration.staffEmail, configuration.staffPassword);
  expect(await staff.evaluate("!document.querySelector('#primary-navigation a[href=\"users.html\"]') && !!document.querySelector('#primary-navigation a[href=\"returns.html\"]')"), 'Staff menus match backend permissions');
  await staff.goto('/pages/products.html'); expect(await staff.evaluate("document.getElementById('addProductBtn').hidden && document.querySelector('#stats .stat-card:last-child').hidden"), 'Staff product writes and cost totals hidden');
  await staff.goto('/pages/pos.html'); await staff.fill('#pos-search', 'FRONTEND-CABLE'); await delay(200); await staff.click(`[data-product="${productId}"]`);
  await staff.fill('[data-quantity="0"]', '3'); await staff.fill('#pos-discount-type', 'percent'); await staff.fill('#pos-discount-value', '10.00');
  await staff.fill('#pos-tendered', '100.00');
  expect(await staff.evaluate("document.getElementById('pos-total').textContent.includes('72.56')"), 'exact discounted and taxed checkout preview');
  const beforePosts = connection.events.filter((e) => e.sessionId === staff.session && e.method === 'Network.requestWillBeSent' && e.params.request.method === 'POST' && new URL(e.params.request.url).pathname === '/api/sales').length;
  await staff.evaluate("document.getElementById('pos-complete').focus(); document.getElementById('pos-complete').click(); document.getElementById('pos-complete').click()");
  await staff.wait("document.querySelector('#pos-receipt-root dialog[open]')", 'checkout committed and receipt opened');
  const posted = connection.events.filter((e) => e.sessionId === staff.session && e.method === 'Network.requestWillBeSent' && e.params.request.method === 'POST' && new URL(e.params.request.url).pathname === '/api/sales').length;
  expect(posted === beforePosts + 1, 'double-click submits checkout once');
  expect(await staff.evaluate("document.querySelector('.pos-receipt').textContent.includes('72.56') && document.querySelector('.pos-receipt').textContent.includes('EGP')"), 'receipt uses server totals and currency');
  const sold = await staff.api("window.VoltixAPI.get('/api/sales',{per_page:1}).then(r=>({id:r.items[0].id,code:r.items[0].sale_code,total:r.items[0].total}))");
  expect(sold.total === '72.56', 'PostgreSQL checkout total');
  expect(await staff.api(`window.VoltixAPI.get('/api/products/${productId}').then(r=>r.product.stock===7)`), 'sale deducted stock once');

  stage = 'Sales details and partial/full returns';
  await staff.goto('/pages/sales.html'); await staff.click(`[data-sale="${sold.id}"]`);
  await staff.wait("document.getElementById('sales-detail').open", 'sale detail');
  expect(await staff.evaluate("document.getElementById('sales-detail-content').textContent.includes('FRONTEND-CABLE')"), 'full sale lines loaded separately');
  await connection.send('Emulation.setTimezoneOverride', { timezoneId: 'America/Los_Angeles' }, staff.session);
  expect(await staff.evaluate("JSON.stringify(window.VoltixSalesLogic.datePreset('month', Date.parse('2026-01-01T22:30:00Z'))) === JSON.stringify({from:'2026-01-01',to:'2026-01-02'})"), 'Sales presets use Cairo even in another browser timezone');
  async function returnUnits(quantity) {
    await staff.goto('/pages/returns.html?sale=' + sold.id); await staff.wait("document.getElementById('returns-search').value.startsWith('S-')", 'sale code resolved to database ID');
    await staff.click('#returns-next'); await staff.fill('#returns-qty-0', String(quantity)); await staff.click('#returns-next'); await staff.click('#returns-review'); await staff.click('#returns-submit');
    await staff.wait("document.getElementById('returns-receipt').open", 'refund receipt');
  }
  await returnUnits(1);
  expect(await staff.api(`window.VoltixAPI.get('/api/products/${productId}').then(r=>r.product.stock===8)`), 'partial return restored stock once');
  await returnUnits(2);
  expect(await staff.api(`window.VoltixAPI.get('/api/products/${productId}').then(r=>r.product.stock===10)`), 'full return restored original balance');
  expect(await staff.api(`window.VoltixAPI.get('/api/sales/${sold.id}').then(r=>r.sale.status==='fully_returned' && r.sale.refunded_total==='72.56')`), 'refund rounding reconciles to original payment');
  console.log('Browser: Staff checkout, double-click guard, Sales details, partial/full refunds and stock reconciliation passed.');

  stage = 'public supplier request from a separate browser session';
  await publicTab.goto('/supplier-request.html');
  for (const [selector, value] of [['#company-name','Frontend Public Supplier'],['#contact-person','Public Contact'],['#supplier-email','public-frontend@voltix.test'],['#supplier-phone','+201001234568'],['#supplier-address','Cairo']]) await publicTab.fill(selector,value);
  await publicTab.submit('#supplier-request-form'); await publicTab.wait("document.getElementById('request-feedback').dataset.state === 'success'", 'public request PostgreSQL submission');
  await admin.goto('/pages/suppliers.html'); await admin.click('#supplier-requests-tab'); await admin.fill('#request-search', 'Frontend Public Supplier');
  await admin.wait("document.querySelector('[data-request-approve]')", 'request visible in another browser context');
  await admin.click('[data-request-approve]'); await admin.submit('#request-review-form'); await admin.wait("!document.getElementById('request-review-form')", 'request approval');
  expect(await admin.api(`window.VoltixAPI.get('/api/products/${productId}').then(r=>r.product.stock===10)`), 'request approval does not change stock');

  stage = 'public product offer and administrative rejection';
  await publicTab.goto('/supplier-request.html'); await publicTab.fill('#request-type', 'products');
  for (const [selector, value] of [['#company-name','Frontend Rejected Offer'],['#contact-person','Offer Contact'],['#supplier-email','offer-frontend@voltix.test'],['#supplier-phone','+201001234569'],['#supplier-address','Cairo'],['#product-name','Offered hardware'],['#product-category','Accessories'],['#product-quantity','2'],['#product-unit-price','12.50']]) await publicTab.fill(selector,value);
  await publicTab.fill('#expected-delivery-date', exact.cairoDate()); await publicTab.submit('#supplier-request-form');
  await publicTab.wait("document.getElementById('request-feedback').dataset.state === 'success'", 'public product offer submission');
  await admin.goto('/pages/suppliers.html'); await admin.click('#supplier-requests-tab'); await admin.fill('#request-search', 'Frontend Rejected Offer');
  await admin.click('[data-request-reject]'); await admin.submit('#request-review-form'); await admin.wait("!document.getElementById('request-review-form')", 'product offer rejected');
  expect(await admin.api("window.VoltixAPI.all('/api/supplier-requests',{q:'Frontend Rejected Offer'}).then(r=>r[0].status==='Rejected' && r[0].offered_unit_price_egp==='12.50' && r[0].quantity===2)"), 'product offer decimal and decision persisted');

  stage = 'Dashboard, reports, persistence, responsive layout and logout';
  await admin.goto('/pages/reports.html'); await admin.click('[data-range="all"]');
  await admin.wait("window.VoltixReports.getSnapshot()?.sales.some(s=>s.sale_code === " + JSON.stringify(sold.code) + ")", 'canonical report transaction journal');
  expect(await admin.evaluate("document.getElementById('sales-table-body').textContent.includes('Frontend Staff')"), 'reports render backend transactions');
  await admin.click('#tab-btn-products'); expect(await admin.evaluate("document.getElementById('top-products-table-body').textContent.includes('Frontend')"), 'product reporting with catalog enrichment');
  await admin.click('#tab-btn-staff'); expect(await admin.evaluate("document.getElementById('staff-performance-table-body').textContent.includes('Frontend Staff')"), 'cashier report uses stable employee data');
  stage = 'all five report CSV exports';
  for (const type of ['summary','sales-trend','products','cashiers','inventory']) { await admin.fill('#report-export-type',type); await admin.click('#btn-export-csv'); await delay(200); }
  expect(connection.events.filter((e) => e.sessionId === admin.session && e.method === 'Network.requestWillBeSent' && /\/api\/reports\/[^/]+\/export/.test(e.params.request.url)).length === 5, 'all five report CSV endpoints requested');
  stage = 'Sales CSV export';
  await admin.goto('/pages/sales.html'); await admin.click('#sales-export'); await delay(200);
  expect(fs.readdirSync(downloads).some((name)=>name.includes('sales')), 'Sales CSV downloaded from backend');
  await admin.goto('/pages/reports.html');
  stage = 'responsive reports and Dashboard';
  for (const width of [1440, 390]) {
    await connection.send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 500 }, admin.session);
    expect(await admin.evaluate("document.documentElement.scrollWidth <= innerWidth + 2"), 'report layout fits viewport ' + width);
  }
  await admin.goto('/pages/dashboard.html'); expect(await admin.evaluate("document.getElementById('dashboard-stats').children.length >= 7"), 'real Dashboard cards');

  stage = 'insufficient stock and ambiguous network outcomes';
  await staff.goto('/pages/pos.html'); await staff.fill('#pos-search', 'FRONTEND-CABLE'); await delay(200); await staff.click(`[data-product="${productId}"]`);
  await staff.fill('[data-quantity="0"]', '3'); await staff.click('input[name="payment"][value="card"]');
  async function adjust(change, quantity) {
    await admin.goto('/pages/inventory.html'); await admin.click(`[data-adjust="${productId}"]`);
    await admin.fill('#direction', String(change)); await admin.fill('#adjustQty', String(quantity)); await admin.fill('#reason', 'Recount');
    await admin.submit('#adjustForm'); await admin.wait("!document.getElementById('adjustForm')", 'stock adjustment form');
  }
  await adjust(-1, 9);
  const beforeFailure = await staff.api("window.VoltixAPI.get('/api/sales',{per_page:1}).then(r=>r.total)");
  await staff.click('#pos-complete');
  await staff.wait("document.getElementById('pos-toasts').textContent.toLowerCase().includes('insufficient stock')", 'server insufficient-stock rejection');
  expect(await staff.api("window.VoltixAPI.get('/api/sales',{per_page:1}).then(r=>r.total)") === beforeFailure, 'failed checkout creates no sale');
  await adjust(1, 9);
  await staff.goto('/pages/pos.html'); await staff.click('#pos-clear'); await staff.fill('#pos-search', 'FRONTEND-ADAPTER'); await delay(200); await staff.click(`[data-product="${secondId}"]`);
  await staff.click('input[name="payment"][value="card"]');
  await staff.evaluate(`(() => { const original = window.fetch; window.fetch = async (url, options) => { if (url === '/api/sales' && options?.method === 'POST') { await original(url, options); window.fetch = original; throw new TypeError('Simulated response loss'); } return original(url, options); }; })()`);
  await staff.click('#pos-complete'); await staff.wait("document.getElementById('api-feedback')?.textContent.includes('uncertain')", 'ambiguous checkout warning');
  expect(await staff.evaluate("document.getElementById('pos-complete').disabled && window.VoltixPOSStore.pendingCheckout()"), 'uncertain checkout locked without retry');
  expect(await staff.api("window.VoltixAPI.get('/api/sales',{per_page:1}).then(r=>r.total)") === beforeFailure + 1, 'lost response still committed exactly one sale');
  await staff.goto('/pages/pos.html'); expect(await staff.evaluate("document.getElementById('pos-complete').disabled && document.getElementById('api-feedback').textContent.includes('uncertain')"), 'uncertain checkout guard survives reload');
  await staff.click('#pos-clear'); await staff.click('#api-feedback button');
  expect(await staff.evaluate("!window.VoltixPOSStore.pendingCheckout()"), 'manual history review releases checkout guard');
  await staff.fill('#pos-search', 'FRONTEND-ADAPTER'); await delay(200); await staff.click(`[data-product="${secondId}"]`); await staff.click('input[name="payment"][value="card"]');
  await staff.click('#pos-complete'); await staff.wait("document.querySelector('#pos-receipt-root dialog[open]')", 'card checkout receipt');
  const cardRequest = connection.events.filter((e) => e.sessionId === staff.session && e.method === 'Network.requestWillBeSent' && e.params.request.method === 'POST' && new URL(e.params.request.url).pathname === '/api/sales').at(-1);
  expect(!Object.hasOwn(JSON.parse(cardRequest.params.request.postData), 'amount_tendered'), 'card request omits cash tender');
  await staff.goto('/pages/products.html'); await staff.fill('#search', 'THIS-DOES-NOT-EXIST'); await delay(350);
  expect(await staff.evaluate("document.getElementById('productRows').textContent.includes('No products found')"), 'empty search results do not seed mock records');
  await connection.send('Network.emulateNetworkConditions', { offline: true, latency: 0, downloadThroughput: -1, uploadThroughput: -1 }, staff.session);
  const networkError = await staff.api("window.VoltixAPI.get('/api/products').then(()=>false).catch(e=>e.code === 'NETWORK_ERROR')");
  expect(networkError, 'read network failure surfaced as an error');
  await connection.send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 }, staff.session);
  console.log('Browser: stock conflicts, card payloads, lost-response guard, reload persistence and network failures passed.');

  stage = 'account suspension, session expiration and logout';
  await admin.goto('/pages/users.html');
  const targetStaff = await admin.api("window.VoltixAPI.all('/api/users').then(rows=>rows.find(u=>u.email === " + JSON.stringify(configuration.staffEmail) + ").id)");
  await admin.click(`[data-action="edit"][data-id="${targetStaff}"]`); await admin.fill('#form-role', 'admin'); await admin.submit('#user-form');
  await admin.wait("document.getElementById('user-modal').hidden", 'employee role updated');
  await staff.api("window.VoltixAPI.get('/api/auth/me').catch(()=>null)"); await staff.wait("location.pathname === '/index.html' && document.body.dataset.ready === 'true'", 'role change revokes prior session');
  await staff.login(configuration.staffEmail, configuration.staffPassword);
  expect(await staff.evaluate("window.VoltixApp.session.role==='admin' && !!document.querySelector('#primary-navigation a[href=\"users.html\"]')"), 'new role and navigation come from PHP');
  await admin.click(`[data-action="edit"][data-id="${targetStaff}"]`); await admin.fill('#form-role', 'staff'); await admin.submit('#user-form');
  await admin.wait("document.getElementById('user-modal').hidden", 'employee role restored');
  await staff.api("window.VoltixAPI.get('/api/auth/me').catch(()=>null)"); await staff.wait("location.pathname === '/index.html' && document.body.dataset.ready === 'true'", 'restored Staff role revokes Admin session');
  await staff.login(configuration.staffEmail, configuration.staffPassword);
  await admin.click(`[data-action="toggle-status"][data-id="${targetStaff}"]`);
  await admin.wait(`document.querySelector('[data-action="toggle-status"][data-id="${targetStaff}"]').closest('tr').textContent.includes('Suspended')`, 'suspend employee');
  await staff.api("window.VoltixAPI.get('/api/auth/me').catch(()=>null)");
  await staff.wait("location.pathname === '/index.html' && document.body.dataset.ready === 'true'", 'suspended session redirected');
  await admin.click(`[data-action="toggle-status"][data-id="${targetStaff}"]`);
  await admin.wait(`document.querySelector('[data-action="toggle-status"][data-id="${targetStaff}"]').closest('tr').textContent.includes('Active')`, 'reactivate employee');
  await staff.login(configuration.staffEmail, configuration.staffPassword);
  const cookieResult = await connection.send('Network.getCookies', { urls: [configuration.base + '/api/auth/me'] }, staff.session);
  const sessionCookie = cookieResult.cookies.find((cookie) => cookie.name === 'VOLTIXSESSID');
  expect(sessionCookie && /^[A-Za-z0-9,-]+$/.test(sessionCookie.value), 'test PHP session located without exposing its identifier');
  const sessionFile = path.join(configuration.cluster, 'sess_' + sessionCookie.value);
  const sessionBytes = fs.readFileSync(sessionFile, 'utf8');
  expect(/last_seen\|i:[0-9]+;/.test(sessionBytes), 'disposable session supports idle-expiry verification');
  fs.writeFileSync(sessionFile, sessionBytes.replace(/last_seen\|i:[0-9]+;/, 'last_seen|i:0;'));
  await staff.api("window.VoltixAPI.get('/api/auth/me').catch(()=>null)");
  await staff.wait("location.pathname === '/index.html' && document.body.dataset.ready === 'true'", 'expired PHP session redirected');
  await staff.login(configuration.staffEmail, configuration.staffPassword);
  await staff.goto('/pages/inventory.html'); expect(await staff.evaluate("document.getElementById('receiveBtn').hidden"), 'Staff cannot receive or adjust inventory');
  expect(await staff.evaluate("Object.keys(localStorage).every(k=>k === 'voltix.rememberedEmail')"), 'business records never stored in browser localStorage');
  await staff.click('#logout-button'); await staff.wait("location.pathname === '/index.html' && document.body.dataset.ready === 'true'", 'server logout redirects');
  expect(await staff.api("window.VoltixAPI.request('/api/auth/me',{auth:false}).then(()=>false).catch(e=>e.status===401)"), 'server session destroyed');
  const errors = connection.events.filter((e) => e.method === 'Runtime.exceptionThrown');
  expect(errors.length === 0, 'no uncaught browser JavaScript exceptions');
  console.log(checks + ' actual-browser and exact-data checks passed; 0 failed.');
})().catch((error) => { console.error('Frontend checks stopped during ' + stage + '. ' + error.message); process.exitCode = 1; })
  .finally(async () => { if (connection) { await connection.send('Browser.close').catch(() => {}); connection.socket.close(); } browser?.kill(); });
