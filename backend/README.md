# Voltix shared PHP backend

Dependency-free PHP 8.2+ backend, developed and tested on PHP 8.4. It reuses the existing PDO PostgreSQL connection and `voltix` schema. **Only `backend/public` is an HTTP document root.** The Phase 2 frontend uses these existing APIs; database installation files and application services are unchanged.

Implemented: centralized routing, method handling, login/logout/current user, native PHP sessions, CSRF protection, database-backed Admin/Staff authorization, employee CRUD with suspension, safe Admin initialization, validation, JSON errors and transaction helpers. Health retains its original `GET /api/health` response and verified-TLS `SELECT 1` behavior.

The combined backend implements products, categories, stock, suppliers, physical receiving and settings alongside POS checkout, sales and return history, receipts, dashboard metrics, five reports and their CSV exports. These modules use the same authentication, PostgreSQL connection and stock ledger. See every endpoint, payload, permission, ownership rule and retry behavior in [API-CONTRACTS.md](API-CONTRACTS.md).

Health is explicitly registered as a public route in `routes.php`. It calls `Services::checkDatabase()` and the existing connection's shared `SELECT 1` probe; it neither authenticates nor starts a session. The original standalone health-only `Application` remains compatible, while a supplied router owns its own route registration. `tests/health.php` checks the registry before constructing Application so constructor side effects cannot mask a missing health endpoint.

## Layout and ownership

| Path | Purpose |
| --- | --- |
| `public/index.php` | Only HTTP entry point; generic unexpected-error handling; closes the session before sending |
| `bootstrap.php`, `autoload.php` | Lazy service wiring and dependency-free Voltix class loading |
| `routes.php` | Shared route registration; Hossam/Yahia extend this file for their modules |
| `src/Application.php`, `src/Http/` | Router, request parsing, request context, JSON envelopes and API exceptions |
| `src/Config/` | Existing literal environment/TLS settings and new session settings |
| `src/Database/` | Existing PDO connection/diagnostics, SQLSTATE translation and READ COMMITTED transaction helper |
| `src/Auth/` | Hash policy, authentication, permission checks and native session implementation |
| `src/Users/` | PostgreSQL employee repository, validation/projection, employee service and initial Admin service |
| `src/Products/`, `src/Inventory/`, `src/Suppliers/`, `src/Settings/`, `src/Modules/` | Catalog, receiving and stock ledger operations, supplier requests, settings and shared module helpers |
| `src/Commerce/` | Checkout, refunds, document history and receipts, scoped dashboard and reports |
| `src/Services.php` | Lazy shared connection, session and application services; explicit dependency injection for tests |
| `bin/init-admin.php`, `bin/init-admin.ps1` | CLI-only Admin initialization with password through stdin/hidden Windows prompt |
| `bin/diagnose-db.php` | Existing private read-only TLS/SELECT 1 diagnostic |
| `bin/check.ps1`, `tests/` | Lint, original offline checks, new offline checks and isolated PostgreSQL/HTTP tests |

The permission catalog and database rules are reused, not duplicated or migrated. Reads use explicit `voltix.*` relations. Runtime PDO uses native parameter binding, nonpersistent connections, exceptions and associative fetches. PostgreSQL's `ATTR_DISABLE_PREPARES` sends each query and its bound parameters together, avoiding named PREPARE/DEALLOCATE round trips; `ATTR_EMULATE_PREPARES` remains false. Transaction helpers enforce READ COMMITTED and roll back failures, including deferred commit failures. The existing last-Admin trigger remains in force.

## Configuration

From the repository root in PowerShell:

```powershell
$phpPath = Join-Path $env:USERPROFILE 'php\php.exe'
& $phpPath -v
& $phpPath --ini
& $phpPath -r "echo extension_loaded('pdo_pgsql') ? 'PDO_PGSQL enabled' : 'PDO_PGSQL missing';"
if (-not (Test-Path -LiteralPath '.env')) {
    Copy-Item -LiteralPath '.env.example' -Destination '.env'
}
```

Use your PHP installation path if different. Enable `extension_dir = "ext"` and `extension = pdo_pgsql` in its loaded php.ini, and retain its matching libpq/OpenSSL DLLs. Composer is not required.

Edit `.env` **privately**. Never display, commit, screenshot or serve it. All eight DB values are required:

| Variable | Requirement |
| --- | --- |
| DB_HOST | Exact Neon DNS hostname; not an IP, URL or connection string |
| DB_PORT | Integer 1–65535; normally 5432 |
| DB_NAME | Exactly `voltix_review`, preserving the existing review-only restriction |
| DB_USER / DB_PASSWORD | Existing PostgreSQL login role and literal private password; these are not employee credentials |
| DB_SSLMODE | Exactly `verify-full`; weaker modes are rejected |
| DB_SSLROOTCERT | Readable absolute trusted PEM CA path, outside the public directory; no semicolons/newlines |
| DB_CONNECT_TIMEOUT | Integer 2–30 seconds |

Use an existing limited runtime SQL role with the grants in [database/README.md](../database/README.md). The backend creates no roles or grants. Runtime must read the users/permission tables and manage permitted employee rows, but must not modify the permission catalog.

An existing trusted PEM bundle can be used. If needed, download the [curl Mozilla CA bundle](https://curl.se/docs/caextract.html) over HTTPS outside the repository:

```powershell
$caDirectory = Join-Path $env:LOCALAPPDATA 'Voltix\certificates'
New-Item -ItemType Directory -Path $caDirectory -Force | Out-Null
$caBundle = Join-Path $caDirectory 'cacert.pem'
Invoke-WebRequest -Uri 'https://curl.se/ca/cacert.pem' -OutFile $caBundle
```

Set DB_SSLROOTCERT to the resulting absolute path privately; forward slashes work on Windows. A readable HTML download page is not a CA certificate. Keep hostname/certificate verification enabled. PHP's cURL/openssl ini CA setting does not replace this libpq setting. See [Neon TLS guidance](https://neon.com/docs/connect/connect-securely).

The existing environment loader anchors `.env` to the repository, regardless of working directory. Process values take precedence. It accepts literal KEY=value, single/double quotes, blank lines, full-line comments, BOMs and Windows line endings. It does not expand variables, run commands, support multiline values or inline comments, or interpret escapes. Quote passwords containing spaces. Passwords reach PDO unchanged as a separate argument: do not URL-encode or paste a connection URL into a field. Malformed/duplicate keys fail closed without showing values.

Session settings are optional; an existing DB-only `.env` remains valid:

| Variable | Default | Rule |
| --- | --- | --- |
| APP_ENV | Effectively production | `development` required for the explicit loopback HTTP exception |
| SESSION_COOKIE_SECURE | true | false allowed only in development and for direct loopback callers |
| SESSION_IDLE_SECONDS | 1800 | Integer 60–28800 |
| SESSION_ABSOLUTE_SECONDS | 28800 | At least idle timeout, at most 86400 |

Secure defaults use HTTPS cookies. Forwarded headers never disable cookie protection. Deployment behind a TLS proxy must still serve clients over HTTPS and preserve Secure cookies. Keep session storage private and writable; use a shared PHP session handler if deploying multiple workers/hosts. Configure login/public-form rate limits at hosting. No CORS policy is enabled; use one frontend/API origin in deployment.

## Run and verify

### Same-origin local development

From the repository root in Windows PowerShell:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\serve.ps1
```

Open **http://127.0.0.1:8000/**. Existing `/index.html`, `/supplier-request.html`, `/pages/*.html`, CSS and JavaScript URLs are preserved. `/api/*` goes unchanged through `public/index.php` and the existing route registry. Stop with Ctrl+C; use `-Port 8001` if necessary. `-PhpPath` overrides the default `$env:USERPROFILE\php\php.exe`.

The launcher binds only `127.0.0.1` and sets `APP_ENV=development` / `SESSION_COOKIE_SECURE=false` for its process, restoring the caller's values when it exits. The router additionally requires PHP's development server, a loopback client and loopback Host header. The existing SessionConfig enforces the loopback-only cookie exception; HttpOnly, SameSite=Strict and path `/api` remain in force. `.env`, database TLS, PHP configuration files and production cookie defaults are unchanged.

`backend/public` remains the document root. `dev-router.php` serves only the named frontend pages and allowlisted public asset paths/types; it checks resolved file targets and never falls back to arbitrary static serving. Dotfiles, backend source, SQL, docs, tests and directory listings are unavailable over HTTP. Do not use this development router for production hosting or serve the repository root with a static server.

Read-only startup checks are `GET /api/health` (verified TLS plus SELECT 1) and `GET /api/auth/csrf` (anonymous PHP session/cookie, no database write). No setup, seed, migration or test suite runs at startup. The connected frontend uses the same origin for sessions, CSRF and business operations; see the [Phase 2 report](../docs/frontend-integration.md).

### Local page-loading performance

The Windows PHP development server handles requests in one process. Frontend `Promise.all` does not make its database work concurrent; requests wait behind each other. PHP's `PHP_CLI_SERVER_WORKERS` option is not supported on Windows ([PHP manual](https://www.php.net/manual/en/features.commandline.webserver.php)). `Services` shares one lazy PDO connection within a request; every subsequent HTTP request opens another verified-TLS connection. Native PHP sessions also retain their file lock until the request finishes.

Identical GETs now share only an in-flight request. Entries disappear on success or failure, and writes invalidate sharing before and after completion, so post-write reads cannot join an older request. Abortable requests and CSV responses remain independent. There is no settled-response, identity, localStorage or cross-page business-data cache. Every API request still validates the current session and database account/permissions. Initial navigation checks identity once; foreground transitions coalesce focus/visibility notifications, while cross-tab changes and back/forward restoration still revalidate and refresh.

Products loads products, categories, suppliers and settings, without an unused inventory summary. Suppliers loads products and suppliers; its unused categories, settings and inventory-summary reads are omitted. Inventory retains its summary and movement reads.

Read-only measurements on 2026-12-11 used the existing Neon configuration and verified TLS. Three simultaneous session-free health requests completed at 1.53, 3.94 and 5.37 seconds, confirming serialization. Fresh connections typically took about one second; the inventory view itself executed in about 0.1 milliseconds. A one-shot query including statement cleanup took about 414 ms with named prepares and 135 ms with single-call native binding. The driver option is documented in the [PHP PostgreSQL manual](https://www.php.net/manual/en/class.pdo-pgsql.php#pdo-pgsql.constants.attr-disable-prepares).

Two interleaved samples of the Products startup service-query workload, including a fresh connection and account/permission reads per resource, totaled **18.00-22.45 seconds before** and **7.50-7.88 seconds after**. These were CLI read-only profiles of the actual SQL/services, not authenticated browser-navigation measurements; diagnostic transaction setup/rollback was excluded. No login, password initialization or Neon record writes were performed. Remaining connection/network latency and the single-process Windows server still limit navigation speed, especially on pages with many independent API requests. Reload the page to load the updated JavaScript.

Offline scheduling/security regressions require only the existing Node.js installation and never read `.env` or access a database:

```powershell
node backend/tests/frontend-unit.cjs
```

The performance change passed 31 offline frontend scheduling/security checks, 94 existing offline PHP checks, 94 shared-foundation checks, 23 health-route checks, 427 disposable PostgreSQL/HTTP checks, 117 installed-browser/exact-data checks and all 95 SQL assertions. Browser checks confirm one identity request per Products navigation, no unused summary request, one HTTP request for simultaneous identical reads, and a fresh request for a subsequent read. Integration tests exercise native text/integer/boolean binding, injection handling, sessions, CSRF, role changes, suspension, expiry and post-write stock reconciliation on the isolated local database.

### Existing backend checks and API-only server

Offline checks do **not** load `.env`, connect to Neon or execute SQL:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\check.ps1 -PhpPath $phpPath
```

Run the full safe local PostgreSQL and HTTP suite when PostgreSQL binaries are installed:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\check.ps1 -PhpPath $phpPath -Integration `
    -PostgresBin 'C:\Program Files\PostgreSQL\18\bin'
```

This creates a temporary cluster on a random loopback port and installs the existing schema only there. It exercises authentication, employees, catalog, inventory, suppliers, settings and commerce, including an HTTP receiving → checkout → return → inventory/reporting workflow, then runs all 95 existing SQL assertions. Two independent database connections contend for the last unit during checkout and again during a refund. HTTP and race workers use a limited runtime role without ledger UPDATE/DELETE or schema CREATE privileges. The test connector verifies the database name, loopback address and generated cluster's actual data directory before mutations. No existing database is reused, and tests never load `.env` or contact Neon. The runner stops the cluster and removes its verified temporary directory after success. Failed-run files are retained for diagnosis.

Append `-Frontend` to the integration command to run actual headless Chrome/Edge against that same disposable database. It uses the installed Node.js built-ins and browser DevTools protocol, with no npm packages or test framework. Random employee passwords travel through stdin and browser memory; credentials and session identifiers are not printed. Separate Admin, Staff and public browser contexts exercise the complete receiving/sale/partial-and-full-refund flow, management forms, real API pagination/exports, role changes, suspension, expiration and network failures. Browser profiles, downloads and PHP session files stay inside the disposable cluster. `VOLTIX_BROWSER_PATH` can select an already installed Chrome/Edge executable. The optional browser checks fail explicitly if their tools are missing.

Start local HTTP development with process-only overrides (the existing private `.env` does not need editing):

```powershell
$env:APP_ENV = 'development'
$env:SESSION_COOKIE_SECURE = 'false'
& $phpPath -d display_errors=0 -d display_startup_errors=0 -d expose_php=0 `
    -S 127.0.0.1:8000 -t backend/public backend/public/index.php
```

These overrides apply only to local browser session cookies; database TLS remains verify-full. Do not bind this development server publicly. For hosting, expose only `backend/public` and route API requests to index.php. The router never falls through to a static server for unknown paths. Never serve the repository root after adding `.env`.

From a second terminal:

```powershell
curl.exe --silent --show-error --include http://127.0.0.1:8000/api/health
curl.exe --silent --show-error --head http://127.0.0.1:8000/api/health
curl.exe --silent --show-error --include --request POST http://127.0.0.1:8000/api/health
curl.exe --silent --show-error --include http://127.0.0.1:8000/api/auth/me
curl.exe --silent --show-error --include http://127.0.0.1:8000/.env
```

Expected: health 200 with `{"success":true,"data":{"status":"ok"}}` when the verified connection works; HEAD has no body; POST health is 405 with `Allow: GET, HEAD`; anonymous me is 401; private paths are 404. Health failures remain generic 503. Reading health is not proof of employee permissions or all table grants.

For authenticated manual requests, keep one cookie jar outside the repository, GET `/api/auth/csrf`, and send the token header on login. Supply passwords from an interactive client/private stdin, never a command-line literal or checked-in request fixture. Use the new token returned by login for writes and logout; see [API-CONTRACTS.md](API-CONTRACTS.md).

## Initialize the first usable Admin password

Run only when you intentionally want to initialize/reset that account in the configured review database. This command **writes the selected Admin password**; the normal test and diagnostic commands do not. No setup command was run against Neon as part of this implementation.

For the existing seeded active Admin, use the hidden prompt:

```powershell
& backend/bin/init-admin.ps1 -PhpPath $phpPath `
    -Email 'admin@voltix.test' -ResetPassword
```

If the installed schema has **no active Admin**, create one instead:

```powershell
& backend/bin/init-admin.ps1 -PhpPath $phpPath `
    -Email 'your-admin@example.com' -EmployeeCode 'EMP-001' -Name 'Store Administrator'
```

The prompt confirms the password and sends UTF-8 through stdin without a password argument, environment variable or temporary file. The PHP command is also available for a trusted stdin-capable secret tool:

```powershell
& $phpPath backend/bin/init-admin.php --help
```

Creation requires employee code/name and refuses a second active Admin. Existing active Admins are left unchanged unless reset is explicit; reset to the current password is a no-op. Setup never promotes Staff or reactivates a suspended account. An existing email/code conflict returns a sanitized error. Keep the chosen password private; no password/hash is printed. Create other accounts through the authenticated Users page or employee API. The connected frontend has no demo credentials.

## Security and extension behavior

- One authentication source: `voltix.users`, with `password_verify`, Argon2id/bcrypt hashing and login-time rehash. No frontend demo credentials, token auth or session-provided role claims are accepted.
- Native sessions use strict IDs, cookie-only transport, HttpOnly, SameSite=Strict, Secure by default, explicit idle/absolute timeouts and login ID/token rotation. Account changes/new login revoke older sessions; suspended accounts cannot log in. Logout destroys server state and cookie.
- All cookie-authorized writes, including login/logout, require a session-bound `X-CSRF-Token`. Authorization runs before parsing protected write payloads. Employee route and service checks both enforce Admin plus users:write. Self-removal and last-Admin rules are preserved. Deactivation sets suspended without losing historical FKs.
- JSON errors never expose/log native SQL/libpq exception messages, SQL parameters, hashes, passwords or traces. Database errors are translated by SQLSTATE. Unknown paths and disallowed methods do not open a database or session. Shared validators reject readonly/unknown fields and malformed values.
- All modules use the shared route registration, Context, Services, Validator, JsonResponse, ApiException and Transaction conventions. Receiving, stock adjustments and checkout acquire product locks in the same order and post to one stock ledger. Shared actor rechecks, cost/contact projections, CSV formula protection and rollback behavior apply across the combined backend.

The PHP session and hash behavior follows the [PHP session security guidance](https://www.php.net/manual/en/session.security.ini.php) and [password hashing documentation](https://www.php.net/manual/en/function.password-hash.php). This repository contains no deployment, HTTPS proxy, login rate-limit service or operational backup/restore system.

## Diagnose a database failure safely

```powershell
& $phpPath -d display_errors=0 -d display_startup_errors=0 -d log_errors=0 `
    -d zend.exception_ignore_args=1 backend/bin/diagnose-db.php
```

The existing CLI diagnostic uses the exact runtime environment loader/connection and only SELECT 1. Exit 0 means verified TLS/authentication plus SELECT 1 succeeded; exit 1 reports fixed categories and configuration-source/presence booleans. It never prints values, credentials, DSNs, native exceptions, certificate paths or traces. Process-override metadata helps identify stale inherited DB values. Check AUTHENTICATION_FAILED, TLS_*, CONFIG_* or network categories privately without weakening TLS. On 2026-12-07, this diagnostic returned OK against the current private review configuration: verified TLS/authentication and SELECT 1 succeeded. No application tables were read or changed by that check.

Do not run schema.sql, seed.sql or verify.sql against Neon as an ordinary backend readiness check. Database deployment/migrations and runtime grants are separate reviewed work.

## Validation record and remaining work

The temporary `test/backend-integration` branch combines `origin/backend-ya` with the existing commerce APIs. No database migration is required. The combined suites retain authentication/session/employee, catalog/inventory/supplier/settings, checkout/return/reporting, rollback and concurrent-posting coverage. They also exercise physical receiving through checkout and return, then reconcile inventory, dashboard, reports and CSV exports through HTTP.

Run `bin/check.ps1 -Integration` to execute the offline checks, the combined HTTP/concurrency suite with limited runtime grants and all 95 existing SQL assertions in a fresh disposable local cluster. Production configuration and `.env` are not used by these tests.

On 2026-12-08, the combined check passed syntax checks for 59 PHP files, 94 existing offline checks, 91 shared-foundation checks (including shared CSV regressions), 23 health-route checks, 423 PostgreSQL/HTTP integration checks and all 95 SQL assertions on PHP 8.4.28 and PostgreSQL 18.4. The combined HTTP scenario receives 14 units, sells five, restocks one of two returned units and reconciles ten remaining units across inventory, dashboard and reporting; payment/refund/net amounts are exactly `77.00`/`27.50`/`49.50`.

Phase 2 now supplies the same-origin API client and page controllers, with actual installed-browser checks on the disposable database. See the [integration report](../docs/frontend-integration.md) for current results and limitations. Production HTTPS/proxy deployment and operational backups still require operator setup and validation. Hosted credentials and private Admin initialization belong to the deployment operator.
