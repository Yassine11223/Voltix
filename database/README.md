# Voltix Phase 2 PostgreSQL foundation

Database-only implementation for `feature/postgresql-database`. The frontend and PHP have not been changed. All application objects live in the `voltix` schema. This is an initial installation, not a migration or an automatic browser-data importer.

The files target PostgreSQL 16+ and use core SQL/PL/pgSQL features without extensions or superuser operations. They were executed locally on PostgreSQL **18.4** in an isolated temporary cluster. Neon itself has **not** been contacted or modified. Review this design and run it in a separate Neon review database before using an operational database.

## Files and execution order

| File | Purpose |
| --- | --- |
| [schema.sql](schema.sql) | 16 tables, 4 views, indexes, constraints, transaction posting and integrity triggers; includes the role/permission catalog and initial store settings |
| [seed.sql](seed.sql) | Optional demonstration employees, categories, suppliers, products, requests, deliveries, sales, returns, and adjustments |
| [verify.sql](verify.sql) | 95 SQL assertions with self-contained fixtures; forces deferred checks and rolls everything back |
| [ERD.md](ERD.md) | Mermaid diagram of every table and FK relationship |
| [README.md](README.md) | Source analysis, decisions, setup, usage, security, verification, and backend handoff |

Run `schema.sql`, optionally `seed.sql`, then `verify.sql`. `schema.sql` installs into a new `voltix` schema and fails if that schema already exists. It contains no drops or silent replacements. `seed.sql` requires an empty business dataset and refuses to overwrite existing data. Both files are atomic transactions. A future schema change needs a separate reviewed migration; rerunning this initial installation is not an upgrade strategy.

## Repository analysis and traceability

The technical references are the actual JavaScript stores and controllers, the forms in `pages/` and `supplier-request.html`, the two existing browser test files, [the SRS](../docs/srs.md), [the POS specification](../docs/POS_SPEC.md), [inventory integration notes](../docs/inventory-integration.md), and [supplier request documentation](../docs/supplier-requests.md). `js/data.js`, `js/storage.js`, and `docs/architecture.md` are empty; they provide no additional contract.

| Existing implementation | Observed data/rule | Database mapping |
| --- | --- | --- |
| `js/auth.js`, `js/app.js`, `js/users.js` | Email login; employees have employee ID, name, phone, role, active/suspended status and last activity; only `admin` and `staff` | `users`, `roles`, `permissions`, `role_permissions`; timestamp last activity and hashed passwords |
| `js/inventory-store.js`, `js/products.js` | Product ID, normalized unique SKU, name, category, price, cost, stock, threshold, one optional supplier, description, active/archived, timestamps | `products`, `categories`, optional supplier FK, ledger-derived stock |
| `js/inventory.js` | Initial stock, signed adjustments with reason/note, multi-product receiving with supplier and delivery/invoice reference | `stock_movements`, `stock_receipts`, `stock_receipt_items` |
| `js/pos-store.js`, `js/pos.js` | One sale with distinct product lines, current prices at checkout, customer name/note, none/percent/fixed discount, discount before tax, cash/card, tender and change | `sales`, `sale_items`; sale and item snapshots; generated line total and change |
| `js/sales.js`, `js/returns.js` | Sale lookup, partial/full return state, staff own sales limited to seven days, own processed return history | Derived balance/summary views; permission scopes; PHP must filter reads |
| `js/pos-store.js` | Staff discounts capped at 10%; 14-day returns with Admin override; prorated refunds capped at paid total and final-cent reconciliation | Posting triggers, sale-row locks, exact `NUMERIC` arithmetic |
| `js/supplier-request-store.js`, public/review controllers | One application or one proposed product per request; public submit; Pending to Approved/Rejected; link/create supplier; no stock side effect | `supplier_requests`; conditional fields and review constraints; receiving remains separate |
| `js/settings.js` | Store profile/branch label, currency symbol, tax percentage, receipt text, auto print/scan sound, threshold and stock flags | Singleton `store_settings`; sale snapshots of calculation/stock flags |
| `js/dashboard.js`, `js/reports.js` | Sales, cashier/product summaries, current stock and inventory value; no additional durable report entities | Views and queries over canonical transactions; no duplicated report tables |
| `js/receipt.js` | Snapshot transaction lines and employee names, current store profile on receipts | Stored sale/return amounts and names; future receipt rendering may read current store profile |

No supplier accounts, online orders, customer directory, warehouses, brand/barcode catalog, purchase/payment gateways, stored carts, or notification entities were added. The frontend has no authoritative persisted fields for those features. A `store_branch` value is a label, not a separate stock location. Sales record the payment method; no real card processing is performed.

### Discrepancies and decisions requiring review

| Evidence | Difference or gap | Decision in this foundation |
| --- | --- | --- |
| SRS SR1.2 vs `auth.js`/`users.js` | Login checks two fixed demo users; employee CRUD writes another list and does not affect login or suspension. Prototype records contain plaintext passwords. | One employee source with hash encodings and status; PHP must authenticate it. No frontend credentials are copied. |
| `reports.js`/`settings.js` vs inventory/POS stores | Reports use `voltix.sales` / `voltix.products` and seed independent fixtures. Operational data uses underscore keys. POS mirrors new sales only; returns do not update that mirror. Backup/reset inspect dot-prefixed keys and miss core operational records. | One canonical dataset. Reports must choose gross vs net/refund-period reporting explicitly. Browser JSON backups are not PostgreSQL backups or a safe migration source. |
| SRS SR3.6/SR4.9 vs POS settings | The SRS expects every sale to deduct stock; `autoDeductStock=false` skips it. `preventNegativeStock=false` permits an oversale in the store, although the POS UI still clamps cart quantities and inventory normalization can hide negative values. | Both options are retained and snapshotted. Default is deduction on / negative stock blocked. Ledger and view retain real negative balances when explicitly enabled. Decide whether these prototype toggles should survive in the operational backend. |
| SRS SR6.9 / return decision table vs `returns.js` | Defective/damaged reasons initially uncheck restock, but the user can recheck it. | Preserve the explicit restock choice for active products. PHP must validate actual resale suitability; enforcing a blanket reason-based prohibition would change existing behavior. |
| `app.js` vs return controllers | Staff navigation omits Returns, but Sales links to it and `STAFF_CAN_PROCESS_RETURNS=true`. Dashboard's staff sales filter is broader than Sales' strict own-ID/seven-day filter. | Staff return permission exists; posting enforces own sale within seven days. Page-specific read visibility must be resolved in PHP; the schema does not silently invent a navigation change. |
| Supplier form vs settings/inventory | Offers explicitly use EGP; settings default to `$`, inventory formatting hardcodes USD. | `offered_unit_price_egp` preserves the declared offer currency; sale currency symbol is snapshotted. No currency conversion is inferred. Agree a store currency before operational purchasing. |
| `deleteProduct()` vs historical integrity | Prototype hard-deletes products and writes a zero-change `delete` marker, leaving transaction references in browser data. | Historical product FKs restrict deletion; archive instead. The ledger has five quantity movement types. No `delete` movement is needed because deleting catalog history is blocked. Never discard stock through a product delete. |
| `receiveDelivery()` vs current stored movements | The receiving UI collects supplier and invoice data, but its movement records do not retain a relational supplier link; repeated generated movement IDs are possible. | Receipt header/lines retain supplier, receiver, reference and quantity; identity keys and one movement per source line enforce integrity. References are not unique: the prototype permits repeated invoice text and split deliveries. |
| Settings vs individual product forms | The global warning threshold is not propagated to product thresholds; product creation uses 5. Settings defaults `autoPrint=true`, while POS fallback is false if settings have never been initialized. | Keep per-product thresholds independent. Initialize explicit settings from the settings controller, including auto print on; do not retroactively change thresholds. |
| Employee safeguards | Self-demotion/deletion/suspension and last-Admin checks vary between UI actions. | Database protects the last active Admin and historical FKs. PHP must also prevent self-removal using authenticated identity. |

These differences are reported for review; no existing application files were edited to resolve them.

## Tables and relationships

| Table | Stored facts and important relationships |
| --- | --- |
| `roles` | The two application roles, keyed by code |
| `permissions` | The implemented operations and distinct own/all scopes |
| `role_permissions` | Role-to-permission mapping, composite PK; the only mapping with delete cascades |
| `users` | Employee account and directory in one table; unique employee code and case-insensitive email; FK to role |
| `categories` | Product categories with normalized unique names |
| `suppliers` | Company/contact directory, normalized unique company names; optional contacts may be shared across companies |
| `products` | Current product metadata, price/cost, status and threshold; required category and optional preferred supplier |
| `supplier_requests` | Immutable submitted company/contact and conditional single-product proposal; optional supplier and reviewer after review |
| `store_settings` | Exactly one seeded configuration row with boolean PK `true`; updates allowed, deletion/truncation blocked |
| `sales` | Posted transaction header, cashier FK/name snapshot, discount/tax/total/payment and stock-policy snapshots |
| `sale_items` | Distinct products per sale, original product name/SKU/price and quantity; generated line total |
| `stock_receipts` | Physical delivery header: supplier, employee receiver, time and external reference |
| `stock_receipt_items` | Distinct received products and positive integer quantities per delivery |
| `returns` | One original sale, processor FK/name snapshot, refund method, note, override flag and refund total |
| `return_items` | Original sale item, quantity, reason, restock choice and actual refund; composite FKs enforce same-sale membership |
| `stock_movements` | Append-only quantity ledger, product/actor FKs, audit snapshots and exactly the appropriate optional transaction-line FK |

FKs retain history with `ON DELETE RESTRICT`; their update behavior is PostgreSQL's default `NO ACTION`. IDs are stable. Referenced categories, suppliers, employees and products cannot be removed. Suspend employees, deactivate suppliers or archive products instead. Transaction headers and lines are immutable once posted. Initial/adjustment errors need an explicit compensating adjustment with a reason; sale refunds use returns. There is no invented void/cancellation workflow.

Case/whitespace normalization preserves the product store's SKU rule. Supplier/category name comparison additionally uses Unicode NFKC, matching public supplier matching. Email/phone indexes support matching candidates; contacts are deliberately not globally unique because the existing UI supports ambiguous matches. PHP must apply the OR matching rules and ask an Admin when several suppliers match. The database does not auto-create suppliers while approving a request.

All money uses bounded `NUMERIC`; quantity columns are integers. Prices must be positive, costs nonnegative, tax 0–100, and document quantities 1–1,000,000. Bounds also reject numeric NaN/infinity. Request dates must be finite, at most year 9999, and not in the past on submission using Cairo's date. Indexed columns cover normalized unique keys, all FK access paths, chronological sales/returns/requests, and per-product ledger sums. Historical price/name snapshots and movement before/after snapshots are intentional audit facts, not competing current product records.

### Derived values

- `product_inventory`: one row per product with stock equal to `SUM(stock_movements.quantity_change)`, zero for no movements; stock status is out at zero or below, low at/below the product threshold, otherwise in stock. Active-only lists must filter `status='active'`.
- `sale_item_balances`: original quantity, summed posted returns, and remaining returnable units.
- `sale_summary`: posted sales, line/unit counts, derived completed/partially returned/fully returned status, total refunded, and net total.
- `return_summary`: posted return headers with original sale code/currency symbol and item/unit counts.

There is no separately editable stock, stored returned-quantity counter, compatibility mirror, or report cache. `sale_summary.net_total` attributes refunds to the original sale; cash flow for a reporting period must instead group sales by `sold_at` and refunds by `returned_at`. Do not sum a header's total after joining it to every item without grouping first.

## Create a Neon review database

1. Choose a separate nonproduction project/database for review. In the Neon Console select the intended project and existing branch, then **Postgres database → Databases → Add database**. Name it `voltix_review` and select its owner. The SQL files do not create databases or change Git branches. See [Neon's database instructions](https://neon.com/docs/manage/databases).
2. Open **Connect**, select that database and owner role, and get its **direct** host with connection pooling disabled. Check the selected target before running SQL. [Neon's connection guide](https://neon.com/docs/get-started/connect-neon) explains the target selection.
3. Use the owner for installation only. Configure TLS with `sslmode=verify-full` and a trusted CA bundle; consult [Neon's secure connection guide](https://neon.com/docs/connect/connect-securely). Do not disable certificate checks to work around certificate setup.
4. Execute the files below. Run verification on a review database because it creates rolled-back fixtures and can temporarily lock/update existing settings and Admin rows. It also advances identity sequences despite rollback.

PowerShell example, from the repository root; replace only the placeholders locally. The password is requested interactively by `psql`, never included in the command, saved in SQL, or added to this repository:

```powershell
$psqlPath = 'C:\Program Files\PostgreSQL\18\bin\psql.exe'
$env:PGSSLMODE = 'verify-full'
$env:PGSSLROOTCERT = '<ABSOLUTE_PATH_TO_TRUSTED_CA_BUNDLE>'
$reviewArgs = @('--host=<DIRECT_HOST>', '--port=5432', '--username=<OWNER_ROLE>',
    '--dbname=voltix_review', '--password', '-X', '--set=ON_ERROR_STOP=1')

& $psqlPath @reviewArgs --file database/schema.sql
if ($LASTEXITCODE -ne 0) { throw 'Schema installation failed; stop here.' }

# Optional: demonstration data on the fresh review database only.
& $psqlPath @reviewArgs --file database/seed.sql
if ($LASTEXITCODE -ne 0) { throw 'Seeding failed; inspect the error before continuing.' }

& $psqlPath @reviewArgs --file database/verify.sql
if ($LASTEXITCODE -ne 0) { throw 'Verification failed.' }
```

Alternatively, select `voltix_review` in the Neon SQL Editor and execute each entire file separately in order. Keep each file's transaction intact. If an error leaves an editor transaction open, issue `ROLLBACK` before continuing. For repeatable CLI testing, the direct `psql` connection is preferred, especially because verification uses temporary objects. Never add `--single-transaction` around these files: they already declare their transaction boundaries.

Neon's pool uses transaction pooling. Future application queries should qualify `voltix.` explicitly or use `SET LOCAL search_path` inside a transaction. Do not depend on a session `SET` surviving the next request. Use direct connections for migrations, verification and `pg_dump`; see [Neon's pooling documentation](https://neon.com/docs/connect/connection-pooling).

## Demonstration data and credentials

The seed creates two active database employee records, `admin@voltix.test` and `staff@voltix.test`; ten categories; three fictional suppliers; eight representative repository products (including low/zero stock and an archived product); four requests (two Pending, one Approved, one Rejected); one two-product delivery; three sales; two returns; and one damage adjustment. The iPhone sale retains 799.99 while its current product price becomes 809.99. The approval has no receiving side effect. `.test`/`.example` values are demonstration contacts.

The two stored bcrypt cost-12 hashes were generated from independent cryptographically random 32-byte secrets. Those inputs were discarded, so there is **no published or recoverable demo password**. These are not hashes of the frontend's public passwords and are not real credentials. No hashing extension is required to load them. Accounts can participate in SQL demonstrations, but usable login credentials must be configured separately when a backend is available.

To choose your own demo password, generate a hash locally with a trusted bcrypt or Argon2id tool. For example, with Python's `bcrypt` package installed in a temporary tooling environment, this prompts without echoing or writing the password:

```powershell
python -c "import bcrypt, getpass; print(bcrypt.hashpw(getpass.getpass('Local demo password: ').encode('utf-8'), bcrypt.gensalt(rounds=12)).decode('ascii'))"
```

Update the desired review account using that locally generated hash; replace the placeholder only in your private SQL session:

```sql
UPDATE voltix.users
SET password_hash = '<LOCALLY_GENERATED_BCRYPT_OR_ARGON2ID_HASH>'
WHERE email = 'admin@voltix.test';
```

Configure Staff independently. Keep hashes and chosen passwords out of commits, shared transcripts, frontend JavaScript and seed modifications. Future PHP should generate hashes with `password_hash`, verify with `password_verify`, and upgrade them with `password_needs_rehash`. The database checks encoding shape; it cannot verify how a supplied hash was generated or the strength of its original password.

## Transaction contract for the future backend

Use short **READ COMMITTED** transactions for all writes. The posting and ledger checks deliberately reject other write isolation levels rather than evaluate aggregates against an older snapshot. Defaults on PostgreSQL satisfy this. Row locks serialize competing changes for each product; original-sale locks serialize all returns of that sale. A transaction advisory lock protects the last active Admin. Product locks are acquired in ID order for multi-item operations. [PostgreSQL's isolation documentation](https://www.postgresql.org/docs/18/transaction-iso.html) explains snapshot and locking behavior.

Each document is assembled and posted in **one connection and one transaction**:

| Workflow | Insert header | Insert lines | Final step before commit |
| --- | --- | --- | --- |
| POS sale | `sales(cashier_id, payment_method, discount_type, discount_value, amount_tendered, customer_name, note)` | `sale_items(sale_id, product_id, quantity)` | `UPDATE voltix.sales SET state='posted' WHERE id=:id` |
| Receiving | `stock_receipts(supplier_id, received_by_id, delivery_reference)` | `stock_receipt_items(receipt_id, product_id, quantity)` | `UPDATE voltix.stock_receipts SET state='posted' WHERE id=:id` |
| Return | `returns(sale_id, processed_by_id, refund_method, override_return_window, note)` | `return_items(return_id, sale_id, sale_item_id, quantity, reason, restock)` | `UPDATE voltix.returns SET state='posted' WHERE id=:id` |

Start with `BEGIN ISOLATION LEVEL READ COMMITTED`; use `INSERT ... RETURNING id` for header IDs, insert all lines, post, then `COMMIT`. Posting sales copies current product prices/names/SKUs and settings, recomputes totals, verifies payment and stock policy, and creates the required ledger rows. Posting receipts creates incoming movements. Posting returns validates original lines, eligibility and cumulative quantities, computes refunds, and creates only selected restock movements. Never insert those transaction movements separately or trust caller-supplied totals/snapshots. A draft that is not posted causes commit to fail. Report success or print a receipt only after a successful commit.

The refund rule follows `calcReturnRefund`: each line prorates the original sale discount and tax, rounds to two decimals, and is capped by the remaining paid balance. If all original units have now been returned, the last line receives any remaining rounding cents. Return item ID order determines allocation within that return. Individual partial refunds can differ by a cent from independently multiplying a displayed rounded per-unit amount; cumulative refunds never exceed the original payment.

Initial stock and adjustments are direct ledger inserts with `product_id`, type, signed quantity, reason, optional reference, and authenticated Admin actor ID. An initial movement may be zero and must be first; an adjustment must be nonzero and cannot take stock below zero. The trigger fills before/after balances, names, SKU, and recorded timestamp. Changing a product's current price changes neither those audit facts nor prior sale lines.

Supplier review needs its own PHP transaction: lock the Pending request, find candidate suppliers by normalized name/email/phone, resolve ambiguity with the Admin, insert or link a supplier, then update status with `supplier_id` and `reviewed_by_id`. Rejection leaves `supplier_id` null. The review trigger sets its timestamp, checks Admin permission and prevents another review. Roll back both supplier creation and review on failure. Public submission must only expose allowed proposal fields; suppliers receive no database login or employee account.

Generated codes are for display/search (`P-`, supplier `S-`, sale `S-`, return `R-`, receiving `D-`, request `SR-`). FKs and future API references use their numeric IDs. Do not infer a supplier from a sale's `S-` code or import legacy opaque browser IDs as numeric FKs. Identity sequences guarantee uniqueness, not gap-free receipt numbering; failures, verification and rollback can leave gaps. Replaying a posted document is rejected. HTTP retry/idempotency and duplicate physical-delivery confirmation still need server-side handling.

### Integrity ownership

| Enforced by PostgreSQL | Still required in PHP / operational policy |
| --- | --- |
| Required fields, PK/FKs, case-insensitive email/name uniqueness, normalized SKU uniqueness across active/archived products, numeric/status/reason bounds | Validate input types before coercion: PostgreSQL can round excess monetary precision and coerce fractional numeric values to integers. Enforce the forms' decimal/integer rules before binding parameters. |
| Atomic posting, nonempty documents, immutable posted records, required stock movements, exact ledger balances and source quantities/products/actors, no duplicate source movement | Own the full transaction and handle errors at commit. Authenticate the actor; do not accept actor IDs or roles as authorization from the browser. |
| Actual sold-item references, same original sale, no cumulative over-return, total refund cap/final reconciliation | Validate item condition, receipt evidence and restock suitability; review the damaged-reason discrepancy above. |
| Active employee permissions for sale, receiving/adjustment, return, review and override; staff 10% discount and own/seven-day returns; Admin 14-day override | Authorize product/supplier/user/settings CRUD and **every read**. SQL views do not filter employees' rows. Staff Sales must use authenticated `cashier_id` and the seven-day window; staff return history filters `processed_by_id`. Dashboard visibility needs the noted decision. |
| Last active Admin protection, employee/product/supplier history retention | Prevent self-deletion/suspension/demotion, authenticate status at login and sensitive actions, enforce session expiry/logout, rate limiting and CSRF protection. |
| Approval cannot masquerade as receiving; no automatic product/stock creation from a proposal | Match suppliers safely and transactionally, prevent duplicate HTTP submissions, confirm physical delivery, and settle the currency mismatch. |
| Current price/tax/discount/payment snapshots, exact cash change and sale/return totals | Show/reconfirm a changed checkout total before committing if a product/settings revision changed; show simulation/payment status honestly. Receipt profile rendering follows current settings unless future requirements demand a full profile snapshot. |

The application permission tables describe business roles. They are **not PostgreSQL login roles, row-level security, or a complete authentication system**. Anyone with a privileged SQL login can supply a different actor ID or alter the schema. Only a trusted backend should hold database credentials. Read access is unfiltered at the SQL level by design; never expose these views or tables directly to Staff browsers or the public form.

## Inspection queries

```sql
SELECT table_name FROM information_schema.tables
WHERE table_schema='voltix' AND table_type='BASE TABLE' ORDER BY table_name;

SELECT product_code, sku, name, stock, stock_status, price, cost
FROM voltix.product_inventory WHERE status='active' ORDER BY name;

SELECT sale_code, sold_at, cashier_name, items_count, total, refunded_total, net_total, status
FROM voltix.sale_summary ORDER BY sold_at DESC;

SELECT sale_id, product_name, unit_price, quantity, returned_quantity, returnable_quantity
FROM voltix.sale_item_balances ORDER BY sale_id, id;

SELECT movement_type, product_name, sku, quantity_change, stock_before, stock_after,
       reference, actor_name, occurred_at, recorded_at
FROM voltix.stock_movements ORDER BY recorded_at DESC, id DESC;

SELECT r.receipt_code, s.name AS supplier, r.delivery_reference, p.sku, i.quantity
FROM voltix.stock_receipts r JOIN voltix.suppliers s ON s.id=r.supplier_id
JOIN voltix.stock_receipt_items i ON i.receipt_id=r.id
JOIN voltix.products p ON p.id=i.product_id;

SELECT request_code, request_type, company_name, status, supplier_id, reviewed_by_id
FROM voltix.supplier_requests ORDER BY submitted_at DESC;
```

## Secure PHP connection handoff

No PHP implementation or credentials are included. When Phase 3 starts:

1. Enable the PHP `pdo_pgsql` extension. Keep host, database, role, password and trusted CA path in the server's secret/configuration store, outside the document root and version control. Do not expose Neon credentials in JavaScript or public supplier forms. [PDO_PGSQL's DSN documentation](https://www.php.net/manual/en/ref.pdo-pgsql.connection.php) lists the supported connection options, including `sslmode`.
2. Use `sslmode=verify-full` with a trusted CA and the Neon hostname; supply username/password separately from SQL. Use a separate limited SQL login for the runtime and the owner only for reviewed migrations. [Neon's role guidance](https://neon.com/docs/manage/roles) explains how SQL-created roles differ from Console-created roles.
3. Use prepared, bound queries; PDO exception mode; and server-side sessions tied to the `users` record. Handle `23514`, `23505`, `23503` / `23001`, and `42501` as validation/conflict/access failures. Retry an entire transaction after a deadlock (`40P01`) only with deliberate retry/idempotency handling; do not retry a validation failure as if it were a transient outage.
4. Keep each operation on one connection from begin through commit/rollback, with the transaction contract above. Use a pooled endpoint only when deployment needs it; keep migrations/verification/backups on direct connections. Do not rely on persistent session settings across pooled transactions.
5. Use database backups/Neon restore facilities plus a tested restore procedure, not the browser export/reset functions. Decide an explicit, validated mapping before importing any existing localStorage data; its duplicate keys, missing FKs and plaintext credentials are not migration-ready.

The owner may create a limited role later with the following **review-only example**. Set its password interactively with `psql`'s `\password voltix_app`, or a secure administrative tool, rather than a password literal in a file. SQL-created roles should have no inherited privileged memberships; confirm that when granting access.

```sql
CREATE ROLE voltix_app LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION;
GRANT CONNECT ON DATABASE voltix_review TO voltix_app;
GRANT USAGE ON SCHEMA voltix TO voltix_app;
GRANT SELECT ON ALL TABLES IN SCHEMA voltix TO voltix_app;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA voltix TO voltix_app;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA voltix TO voltix_app;
GRANT INSERT, UPDATE, DELETE ON voltix.users, voltix.categories, voltix.suppliers,
    voltix.products, voltix.supplier_requests, voltix.sales, voltix.sale_items,
    voltix.stock_receipts, voltix.stock_receipt_items, voltix.returns, voltix.return_items TO voltix_app;
GRANT UPDATE ON voltix.store_settings TO voltix_app;
GRANT INSERT ON voltix.stock_movements TO voltix_app;
```

These privileges serve a single trusted backend with both Admin and Staff endpoints. They do not make a browser-controlled SQL connection safe or authorize an employee. They intentionally omit schema ownership/creation, catalog mutation, ledger UPDATE/DELETE and TRUNCATE. Reassess grants as the backend is built; do not grant the runtime membership in the owner role.

## Verification results and limits

Validation performed **2026-12-06**, using locally installed PostgreSQL **18.4** on an isolated, loopback-only temporary cluster, not the existing PostgreSQL service or Neon:

- A fresh database loaded `schema.sql` then `seed.sql` successfully, with no extensions installed beyond PostgreSQL's built-in `plpgsql`.
- **95/95 assertions passed**, both with the demonstration seed and in a fresh database without it, including table/view/FK inspection; uniqueness and invalid-data rejection; multi-item checkout; historical prices; cash/card totals; atomic failure; receiving; source-linked movements; partial and full returns; exact refund reconciliation; staff/override restrictions; settings flags; last Admin protection; immutable history; and deferred completion checks.
- A fingerprint of every persisted application table before/after verification matched exactly. Test changes rolled back. Sequence advancement is expected and excluded from that row-data check.
- Re-executing either seed or schema was rejected as intended; the persisted application data remained unchanged.
- Independent two-connection tests held the first transaction open while the second competed. Concurrent checkout could not oversell; concurrent returns could not refund the same units twice; concurrent Admin suspensions retained one active Admin. In each case the second connection waited and then received the expected rejection. Unsupported write isolation was also rejected explicitly. These were additional local tests, separate from the 95-assertion SQL file.
- The documented limited runtime-role grants were exercised locally: sale, return and receiving posting worked, while permission-catalog mutation, schema creation privilege and ledger truncation remained unavailable.
- The isolated test server was stopped after testing; the pre-existing PostgreSQL service remained running. Automatic approval review blocked recursive cleanup, so the temporary cluster files were retained outside the repository.

Only PostgreSQL 18.4 was executed. PostgreSQL 16/17 and Neon's managed environment were reviewed for compatible features but were not executed here. The frontend has not been connected to this database or regression-tested as part of this database-only change. No PHP authentication, authorization, connection pooling, cross-device public form, or operational backup/restore integration exists yet. No branch switch, commit, push, merge or Neon operation was performed.

For your next review, agree the currency, stock-toggle and damaged-restock decisions above; inspect the schema/ERD; create the isolated Neon review database; run the three SQL files in order; and set private demo hashes only if you need usable future login accounts. The database foundation is ready for that Neon review deployment. Operational use still depends on the reviewed PHP transaction/access layer and resolution of the recorded policy differences.
