# Voltix

Electronics retail POS and inventory management with HTML/CSS/vanilla JavaScript, PHP sessions and PostgreSQL.

Phase 2 connects the existing frontend to the existing PHP API. Business records live in PostgreSQL; browser storage holds only remembered email, an unsaved per-user cart and transaction outcome flags. The existing page layout and CSS are preserved.

| User | Access |
| --- | --- |
| Admin | Products/categories, inventory/receiving, suppliers/requests, POS, sales/returns, dashboard/reports, employees and settings |
| Staff | Permission-controlled dashboard, catalog, stock/movements, POS, own recent sales and authorized returns |
| Public supplier | Supplier application or product offer without an employee account |

## Run locally on Windows

From the repository root:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\serve.ps1
```

Open **http://127.0.0.1:8000/**. The public form is **http://127.0.0.1:8000/supplier-request.html**. Stop with Ctrl+C. Use `-Port 8001` if necessary or `-PhpPath 'C:\path\to\php.exe'` for another existing installation. Default PHP: `$env:USERPROFILE\php\php.exe`.

PHP 8.2+ (verified on 8.4), PDO_PGSQL and the private database/TLS environment configuration are required. No Composer, npm, bundler or framework is required. See [backend configuration](backend/README.md#configuration). Employee credentials come from PostgreSQL; there are no frontend demo passwords. Admin initialization is a separate intentional database write described in the backend README and never runs at startup.

Frontend pages and `/api/*` share the same loopback origin. The launcher keeps the HTTP document root at `backend/public` and allows only public frontend files. **Do not use Live Server or expose the repository root**: it contains private environment, database and source files. HTTP session cookie relaxation applies only to loopback development; production defaults stay secure.

## Pages and integration report

Employee login: [index.html](index.html). Public requests: [supplier-request.html](supplier-request.html).

Workspace: [Dashboard](pages/dashboard.html), [Products](pages/products.html), [Inventory](pages/inventory.html), [Suppliers](pages/suppliers.html), [POS](pages/pos.html), [Sales](pages/sales.html), [Returns](pages/returns.html), [Reports](pages/reports.html), [Users](pages/users.html), [Settings](pages/settings.html).

The [Phase 2 integration report](docs/frontend-integration.md) records page/API mappings, changed files, actual validation, safe manual verification and deployment limitations. The [backend contracts](backend/API-CONTRACTS.md) remain authoritative for payloads and permissions.

## Safe regression checks

Offline PHP checks:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\check.ps1
```

Full backend, SQL and actual installed-browser checks:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\check.ps1 -Integration -Frontend
```

The full command requires existing PostgreSQL binaries (default `C:\Program Files\PostgreSQL\18\bin`), Node.js with built-in WebSocket and installed Chrome or Edge. Optional `-PostgresBin` and `-PhpPath` select existing tools. No packages are installed.

Mutation tests create and validate a fresh disposable loopback PostgreSQL cluster, load the existing schema only there, and clean it up after success. They never load the private environment file or write to Neon. The two HTML tests under `tests/` are historical Phase 1 browser-storage checks, superseded by this isolated suite and intentionally inaccessible through the application server.

## Operational limits

- Card transactions are recorded; no payment gateway is implemented.
- Database backup, restore and reset have no API; the existing controls are clearly disabled.
- No automatic import of historical localStorage records occurs.
- Checkout and refunds are never automatically retried. After an uncertain response, review saved history before unlocking submission.
- Large lists are loaded completely before client sorting/pagination; this favors correct totals and ordering over large-dataset efficiency.
- Production needs HTTPS hosting for the public frontend and API on one origin, a limited runtime SQL role, private session storage, rate limits and operational backups. The PHP development server is for loopback use only.

The [SRS](docs/srs.md) and older Phase 1 documents retain their historical design context; use the integration report and API contracts for the connected implementation.
