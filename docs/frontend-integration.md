# Voltix Phase 2 integration report

Branch: `feature/frontend-backend-integration`. Verification date: 2026-12-10 (Africa/Cairo).

The existing HTML/vanilla JavaScript application now uses the existing PHP API and PostgreSQL for supported business operations. CSS files and the page layouts are preserved. The shared client handles session cookies, CSRF rotation, structured errors, exact decimal strings, string IDs, pagination, CSV downloads and visible loading states. No production application service, route, schema or seed file was replaced.

## Pages and actual API connections

All paths below are existing PHP routes. `{id}` means the original database ID string, never a SKU, employee code or displayed document code. Shared workspace scripts are `js/api.js`, `js/data.js` and `js/app.js`.

| Page | Controller(s) | Integration and routes used |
| --- | --- | --- |
| Login — `index.html` | `auth.js` | GET `/api/auth/csrf`, POST `/api/auth/login`, GET `/api/auth/me`. Real employee credentials, session restoration, rotated CSRF and field feedback. Shared workspace logout uses POST `/api/auth/logout` with an empty body. |
| Dashboard — `pages/dashboard.html` | `dashboard.js` | GET `/api/dashboard` for stock/recent documents and a second Cairo-day-filtered request for today's sales/net revenue; GET `/api/settings`. Backend-scoped Admin/Staff metrics, cost visibility, real refunds and empty states. |
| Products — `pages/products.html` | `products.js`, `inventory-store.js`, `pi-ui.js` | GET/POST `/api/products`, PATCH/DELETE `/api/products/{id}`, GET `/api/products/export`; GET/POST `/api/categories`, PATCH/DELETE `/api/categories/{id}`; authorized supplier/settings/stock summary reads. Create/edit, supplier/category association, archive/restore, constrained deletion, search/filter/sort, complete-list pagination and CSV. Initial stock is sent only when nonzero; empty new products have no unnecessary opening movement. Product edits never overwrite stock. |
| Inventory — `pages/inventory.html` | `inventory.js`, `inventory-store.js`, `pi-ui.js` | GET `/api/inventory`, `/api/inventory/summary`, `/api/inventory/export`; GET `/api/stock-movements` and `/api/stock-movements/export`; POST `/api/inventory/adjustments`; GET/POST `/api/stock-receipts`, GET `/api/stock-receipts/{id}`. Real multi-line physical receiving, adjustment forms, history filters, receipt history/details and CSV. Initial stock during product creation is supported; the shared adapter also exposes the existing POST `/api/inventory/initial` without a duplicate stock-mutation path. |
| Suppliers — `pages/suppliers.html` | `suppliers.js`, `supplier-requests.js`, `inventory-store.js`, `supplier-request-store.js`, `pi-ui.js` | GET/POST `/api/suppliers`, PATCH/DELETE `/api/suppliers/{id}`; GET `/api/supplier-requests`, POST `/api/supplier-requests/{id}/review`. Actual contacts, statuses, constraints, full request details from list documents, supplier matching/linking, approval/rejection. Approval does not receive stock. |
| Public request — `supplier-request.html` | `supplier-request.js`, `supplier-request-store.js` | Public POST `/api/supplier-requests` with the actual supplier/product-offer fields, exact EGP unit price and server request code. No employee session or CSRF required by this route. Requests persist across browser contexts. |
| POS — `pages/pos.html` | `pos.js`, `pos-store.js`, `receipt.js` | GET `/api/products` and `/api/settings`; POST `/api/sales`; GET `/api/sales/{id}/receipt`. Real active catalog, unsaved cart, stock, tax, discounts, cash/card payloads, optional scan tone and saved receipt. Only product IDs/quantities and accepted sale inputs are authoritative request fields; prices/totals/cashier/document codes come from PHP. |
| Sales — `pages/sales.html` | `sales.js`, `pos-store.js`, `receipt.js` | GET `/api/sales`, `/api/sales/{id}`, `/api/sales/{id}/receipt`, `/api/sales/export` (authorized Admin). Lists remain summaries; details/line snapshots and receipts are fetched separately. Complete authorized results are filtered, sorted and paginated; Cairo dates and recorded document currencies are respected. |
| Returns — `pages/returns.html` | `returns.js`, `pos-store.js`, `receipt.js` | GET `/api/sales` and `/api/sales/{id}` for eligibility/lines/version; GET/POST `/api/returns`, GET `/api/returns/{id}/receipt`. Sends `sale_item_id` and `X-Sale-Version`; handles partial/full quantities, reasons/restock choices, backend refunds, stock refresh and actual receipts. Staff scope and Admin override remain backend decisions. |
| Reports — `pages/reports.html` | `reports.js` | GET `/api/reports/summary`, `/sales-trend`, `/products`, `/cashiers`, `/inventory` and each report's `/export`; authorized inventory summary, catalog, sales, users and settings enrich existing chart/table fields. Cairo filters, net/gross/refunds, exact money, real product/employee joins and all five CSVs. Inventory is current stock, not a historical stock snapshot. |
| Users — `pages/users.html` | `users.js` | GET/POST `/api/users`, PATCH/DELETE `/api/users/{id}`. Real employee codes, roles, last activity, password validation and activation/suspension. DELETE suspends; historical employee rows remain. Account changes invalidate sessions. No passwords are returned or stored locally. |
| Settings — `pages/settings.html` | `settings.js` | GET/PATCH `/api/settings`, authorized one-row list queries for database record counts. Real profile, tax/currency, receipt, scan sound and inventory settings. Backup/restore/reset controls remain present and explicitly disabled because no API exists. |

## Authentication, money and mutation behavior

- Every internal page waits for `/api/auth/me` and controller initialization before showing the workspace. Menus/actions use returned permissions; PHP remains authoritative. Focus, cross-tab notifications and browser back/forward restoration recheck identity/permissions and refresh data. A 401 destroys the frontend identity and returns to Login; logout destroys the PHP session.
- The API client sends same-origin cookies, keeps CSRF only in memory, accepts rotated tokens, rejects invalid envelopes, and surfaces HTTP/field/network errors. It never automatically retries a write. Visible loading/error states do not substitute fallback records.
- Database bigint IDs remain strings. Display codes are separate. Money/percent inputs stay decimal strings; cents arithmetic uses BigInt for previews and UI aggregates. PostgreSQL owns posted prices, stock, tax, rounding, refunds and document codes. Receipts use saved document currency; no conversion between currencies is invented.
- Checkout and refunds have submission guards and per-user pending-outcome flags. A lost response locks submission across reload until the operator reviews saved history and explicitly unlocks. This is an accidental-resubmission guard, not durable backend idempotency or guaranteed cross-device deduplication.
- Receiving, adjustments, checkout and restocking post exclusively through the existing transactional PHP ledger. There is no second local stock calculation that commits records. A saved transaction whose subsequent receipt/refresh fails is identified as saved, with instructions to reload/open history.
- Backend constraints remain visible: Staff sales are their own recent seven-day sales; return history is their own processed returns; Admin's normal return window is fourteen days with the existing authorized override. Referenced products/categories/suppliers cannot be permanently removed. Employee removal means suspension.

## Browser storage

The production frontend no longer reads/writes authoritative product, supplier, supplier-request, employee, setting, sale, refund or movement keys. Old Phase 1 records are ignored and left untouched; no automatic migration or deletion occurs.

Retained state:

- localStorage: `voltix.rememberedEmail` only.
- sessionStorage: `voltix.cart.<userId>` with unsaved product ID/quantity pairs; `voltix.checkoutPending.<userId>` and `voltix.returnPending.<userId>` with boolean outcome guards. No business document, price, password, cookie or token is persisted here. The unsaved cart is cleared at logout/expired-session navigation.
- BroadcastChannel carries only a refresh notification. Current business lists exist only as API-derived page memory caches.

The two old HTML test files under `tests/` still describe Phase 1 localStorage behavior. They are retained as historical tests, not executed against the connected stores, and are blocked by the application HTTP router. Their coverage is replaced by the disposable-database browser suite.

## Exact changed files

Created:

- `backend/bin/serve.ps1`
- `backend/dev-router.php`
- `backend/tests/frontend.cjs`
- `backend/tests/frontend.php`
- `js/api.js`
- `docs/frontend-integration.md`

Modified:

- `README.md`, `backend/README.md`
- `backend/bin/check.ps1`, `backend/tests/http-router.php`, `backend/tests/integration.php`, `backend/tests/run-integration.ps1`, `backend/tests/foundation.php`
- `backend/src/Modules/ModuleSupport.php`
- `index.html`, `supplier-request.html`
- `pages/dashboard.html`, `pages/products.html`, `pages/inventory.html`, `pages/suppliers.html`, `pages/pos.html`, `pages/sales.html`, `pages/returns.html`, `pages/reports.html`, `pages/users.html`, `pages/settings.html`
- `js/app.js`, `js/auth.js`, `js/dashboard.js`, `js/data.js`, `js/inventory-store.js`, `js/inventory.js`, `js/pos-store.js`, `js/pos.js`, `js/products.js`, `js/receipt.js`, `js/reports.js`, `js/returns.js`, `js/sales.js`, `js/settings.js`, `js/supplier-request-store.js`, `js/supplier-request.js`, `js/supplier-requests.js`, `js/suppliers.js`, `js/users.js`

Backend changes include the development launcher/router, optional test runner hooks, test-only HTTP routing and browser verification. One production serialization fix adds `product_id` to the existing string-ID projection in `ModuleSupport.php`: movement responses had returned this foreign key as a JSON number, violating the existing documented contract and breaking strict catalog/movement joins. Three offline regression checks and an HTTP assertion cover string IDs, bigint precision, integer quantities and null preservation. The public entry point, route registry, authentication/session implementation, application services, database contracts, schema, seed data and private environment configuration are unchanged. No packages/frameworks were installed. No commit, push or pull request was made.

## Local startup and safe checks

From `C:\Users\yassi\Music\Voltix` in Windows PowerShell:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\serve.ps1
```

Open **http://127.0.0.1:8000/**. Public form: **http://127.0.0.1:8000/supplier-request.html**. Default executable: `C:\Users\yassi\php\php.exe`; use `-PhpPath`/`-Port` to select another existing installation/loopback port. Frontend URLs are preserved and `/api/*` reaches the original PHP entry point.

Required locally: existing PHP 8.4 with PDO_PGSQL/libpq, private `.env` database fields, a readable trusted CA for `verify-full`, a reachable configured Neon database, existing schema/grants and an active employee with a privately initialized password. Startup does not initialize or reset accounts, install a schema or seed records. See [backend setup](../backend/README.md#configuration).

Full safe regression command:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\check.ps1 -Integration -Frontend
```

This additionally uses existing PostgreSQL 18 binaries, Node.js 24 and installed Chrome/Edge. The runner provisions a random-port, GUID-named temporary local cluster and checks its actual data directory/database/address before any mutation. HTTP uses the existing limited runtime test role. Browser credentials are generated in memory and sent through stdin; profiles, downloads and test session files remain in that disposable directory. Successful runs stop and remove the verified cluster; failed runs stop it and retain diagnostics. No mutation tests use `.env` or Neon.

## Validation record

Final command: `powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\check.ps1 -Integration -Frontend` exited **0** on PHP 8.4.28, PostgreSQL 18.4, Node.js 24.14.1 and the installed headless Chrome browser.

| Check | Passed | Failed | Skipped |
| --- | ---: | ---: | ---: |
| PHP syntax | 61 files | 0 | 0 |
| Existing offline checks | 94 | 0 | 0 |
| Shared-foundation checks, including new ID regressions | 94 | 0 | 0 |
| Health-route regressions | 23 | 0 | 0 |
| Disposable PostgreSQL/HTTP integration | 424 | 0 | 0 |
| Actual browser and exact-data checks | 113 | 0 | 0 |
| Existing SQL assertions in disposable PostgreSQL | 95 | 0 | 0 |
| Node syntax (22 frontend scripts plus browser runner) | 23 files | 0 | 0 |
| Historical Phase 1 HTML storage suites, superseded | 0 | 0 | 2 suites |

`git diff --check` passed. Browser checks used separate Admin, Staff and public contexts. They exercised all ten workspace pages, product/category/supplier edits and constraints, actual multi-page catalog retrieval, UI pagination, receiving drafts surviving background refresh, movement filtering and server CSV, employee creation/role changes, public applications/offers and approve/reject, cash/card sales, double-click and lost-response protection, stock conflicts, partial/full refunds, exact tax/currency, persisted reloads, all report exports, 1440/390-pixel report layouts, safe database-text rendering, empty search results, suspension, PHP idle expiry and logout. No uncaught browser JavaScript exceptions were recorded.

The main browser sale received ten units, sold three at `25.00` with a 10% discount and 7.50% tax for a server total of `72.56`, then returned one and two units. PostgreSQL reconciled the full `72.56` refund and restored the original ten units. Additional card/network/conflict scenarios used only that same disposable database. Browser profiles and the successful run's verified temporary cluster were cleaned up by the runner.

Read-only checks against the actual running development server:

- `/api/health`: HTTP 200, success/status `ok`, using the existing verified-TLS SELECT 1 probe.
- 49 public page/root/JavaScript/CSS requests: HTTP 200, including Login and every internal page.
- 25 private file paths: HTTP 404; 12 encoded/traversal paths blocked. Environment files, backend/internal PHP, SQL, tests and docs cannot be downloaded.
- Invalid Host: HTTP 403. Session establishment: HttpOnly, SameSite=Strict, path `/api`, Secure disabled only under the development loopback guard. No token, session ID or credential was printed.
- No login, account setup or application record writes were submitted to the configured Neon server during verification.

Earlier development runs stopped on a missing public-form readiness marker, an overly specific supplier error assertion, movement-history checks and an export check clicking a still-busy control. The readiness marker/assertions were corrected and the browser driver now waits for enabled controls; the movement checks exposed the numeric `product_id` serialization defect described above. Background inventory refreshes also now preserve history filters and unsaved receiving lines. These interrupted runs are not counted as successful full runs; their diagnostic temporary directories were retained by the runner. All listed suites completed in the final run.

## Manual workflow

Use a disposable/local test environment for practice. On the normal development server, these steps intentionally create real configured-database records:

1. Sign in with an existing Admin account; reload to confirm the PHP session is restored.
2. In Suppliers create a supplier. In Products create a category/product linked to that supplier, with zero stock and known cost/price. Duplicate its SKU to confirm validation. Edit/archive/restore it as needed.
3. In Inventory receive a physical delivery with two product lines; inspect receipt details and movement history. Reload Products/Inventory to confirm shared PostgreSQL balances.
4. Create a Staff employee with a private password of at least twelve characters (at most 72 UTF-8 bytes). Use a separate browser/profile for Staff; role-scoped menus and write controls should follow the server response.
5. Sell three units in POS with a permitted discount and sufficient cash. Inspect the saved sale code, receipt/tax/change and reduced stock. Card mode records a sale without processing an external payment.
6. Find the sale in Sales, open its full lines/receipt. Return one eligible unit with restock, then return the remaining eligible units; compare server refunds, status and restored stock. Historical details and return receipts should remain available.
7. Review Dashboard net revenue/refunds and Reports date ranges/tabs, then export authorized CSVs. Financial date filters use Cairo; inventory metrics show current stock.
8. Submit an application/product offer from the public form in a separate browser. Review/approve or reject it as Admin. Verify that approval alone leaves inventory unchanged.
9. Change tax/currency/profile/receipt/scan settings and reload POS; verify subsequent checkout previews and saved documents. Backup/restore/reset should remain unavailable.
10. Edit/suspend a Staff account to verify prior-session revocation; reactivate and sign in again. Log out and confirm protected pages return to Login.

The automated suite performs the main workflow and network/session edge cases without touching hosted records. Simulated response loss, forced session expiry and conflict setup belong only to its disposable environment.

## Limits and deployment requirements

- Database backup/restore/reset and real card processing have no backend implementation. Their absence is explicit; no localStorage operation pretends to implement them.
- Complete authorized lists are fetched in backend pages of 100 before UI sorting, pagination and aggregate calculations. This avoids single-page errors, but increases initial requests/memory for large catalogs/history. Existing API exports remain server-generated. No large-volume performance benchmark or cross-page snapshot guarantee is claimed.
- No automatic transaction write retries or durable idempotency keys were added. Cross-device duplicate checkout prevention would require a separately designed backend change. Manual review is required after ambiguous outcomes; backend return versions additionally protect stale return decisions.
- Settings flags reflect existing backend semantics: checkout requires automatic stock deduction; insufficient-stock rejection remains enforced even if the negative-stock preference is off. The default threshold initializes new product forms; it does not rewrite existing product thresholds. Currency symbol changes do not convert historical monetary values.
- Existing text validators reject control characters, including multiline submitted text. The frontend displays the resulting validation errors; it does not loosen backend validation.
- Browser execution uses installed Chrome; other engines, physical printers/scanners, audible-device output, production HTTPS/proxy hosting, multi-host PHP sessions and operational backups are not exercised by this local suite. Legacy HTML storage tests are skipped as superseded. No hosted write workflow is claimed as verified.
- Production needs explicit static-file deployment/allowlists plus the original `backend/public` API entry point on the same HTTPS origin; never expose the repository root or use the loopback dev router as production hosting. Keep Secure/HttpOnly/SameSite cookies, private writable session storage, libpq `verify-full` and its trusted CA, generic error handling, login/public-form rate limits and operational backups. Use the documented limited runtime SQL grants; the current private review credential's broad owner privileges should not be reused for deployment.

All supported frontend integration work is complete under the existing Admin/Staff contracts, with no remaining implementation blocker found in the local checks. A usable hosted employee password and deployed runtime grants must be confirmed privately by the operator; neither was changed to make tests pass. Hosted mutation workflows and production deployment are deliberately unverified, rather than inferred from the health probe.
