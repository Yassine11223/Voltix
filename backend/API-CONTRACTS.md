# Voltix API contracts

Shared foundation and implementation agreement for **Hossam** and **Yahia**. The existing PostgreSQL `voltix` schema, foreign keys, permission catalog and posting triggers are authoritative. No schema migration is part of this work.

**Implemented:** health, authentication, employees, products/categories, inventory/receiving, suppliers/requests, store settings, POS checkout, sales, returns, dashboard and reports. Both implementations share the same authentication, PostgreSQL ledger and API contracts. The existing frontend remains a browser-storage prototype and needs an API adapter.

## Common HTTP contract

- Base path: `/api`. Paths are case sensitive; no trailing slash. GET routes also support HEAD with identical authorization and no response body. Unsupported methods return 405 with `Allow`.
- Cookie authentication uses `VOLTIXSESSID`. No bearer tokens, supplier accounts, caller-selected roles or browser-storage identities.
- Before login, GET `/api/auth/csrf` using the same cookie jar. Send its token as `X-CSRF-Token` on POST login. Login returns a replacement token; use that token for subsequent POST/PATCH/DELETE requests, including logout. GET `/api/auth/me` also returns the current token. Tokens are never URL parameters.
- JSON request bodies use `Content-Type: application/json`; maximum 1 MiB, depth 32. Objects are required at the top level. Unknown/readonly fields are rejected. Empty-body endpoints accept no JSON object or form fields.
- Success: `{"success":true,"data":{...}}`. One resource uses its singular name, e.g. `data.user`. Lists use `data: {"items":[],"page":1,"per_page":25,"total":0}`. Page starts at 1; per_page defaults to 25 and is limited to 100. User page is capped at 1,000,000. Business owners must apply equivalent bounded pagination.
- POST creation returns 201 and a `Location` header; retrieval/update/deactivation returns 200. No hard employee deletion or 204 response is used.
- IDs and foreign keys are **positive decimal strings** through PostgreSQL bigint maximum `9223372036854775807`. Display codes are separate fields. Never convert IDs to JavaScript Number.
- Money/percentages are exact decimal **strings**, e.g. `"149.90"`, `"14.00"`; quantities/counts are integers, flags are JSON booleans, absent optional relationships/times are null. Never calculate money with binary floats.
- Employee timestamps are RFC 3339 strings with offsets; other modules must do the same. Date filters use `YYYY-MM-DD`, interpreted as inclusive store days in `Africa/Cairo`; translate the ending day to an exclusive next-day timestamp. Optional timestamp fields are server-generated unless explicitly listed below.
- All responses use `Cache-Control: no-store`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: no-referrer`. Successful CSV exports use `text/csv`. Other successes and all errors use JSON. Do not expose hashes, credentials, SQL, exceptions, DSNs or internal paths.
- Keep browser/API requests on one origin in deployment. No cross-origin credential policy is enabled. A frontend adapter must map existing camelCase names and display codes to these snake_case fields and numeric IDs.

Example error:

```json
{"success":false,"error":{"code":"VALIDATION_ERROR","message":"Check the submitted fields.","fields":{"email":"Enter a valid email address."}}}
```

`fields` is optional and maps field names to fixed messages, never submitted values.

| HTTP | Code | Meaning |
| --- | --- | --- |
| 400 | BAD_REQUEST / INVALID_JSON / UNEXPECTED_BODY | Invalid target, malformed/nonobject JSON, or a forbidden body |
| 401 | UNAUTHENTICATED | Missing, expired, revoked or suspended-account session |
| 401 | INVALID_CREDENTIALS | Same generic message for unknown email, wrong password and suspended account |
| 403 | FORBIDDEN / CSRF_FAILED | Permission denied or missing/invalid token |
| 404 | NOT_FOUND / USER_NOT_FOUND | Unknown endpoint or missing employee; scoped business records must also hide inaccessible IDs with 404 |
| 405 | METHOD_NOT_ALLOWED | `Allow` lists supported methods |
| 409 | DUPLICATE_RECORD / RELATED_RECORD / CONSTRAINT_VIOLATION | Unique, FK or database-rule conflict |
| 409 | SELF_REMOVAL_FORBIDDEN / LAST_ADMIN | Prohibited employee access change |
| 409 | TRANSACTION_CONFLICT | Concurrent change; refresh before retrying |
| 413 / 415 / 422 | PAYLOAD_TOO_LARGE / UNSUPPORTED_MEDIA_TYPE / VALIDATION_ERROR | Input rejected |
| 500 / 503 | INTERNAL_ERROR / SERVICE_UNAVAILABLE | Sanitized unexpected failure or unavailable dependency |

Business modules may add stable specific 409 codes such as `INSUFFICIENT_STOCK`, `ALREADY_REVIEWED`, `RETURN_LIMIT` and `AMBIGUOUS_SUPPLIER`, while preserving this envelope. Do not inspect native exception text to expose it to callers.

## Roles and permissions

Roles are exactly `admin` and `staff`. Each protected request reloads the active employee and `voltix.role_permissions`; roles and permissions from headers, query strings, body fields or frontend sessions have no authority. Employee routes require both Admin role and `users:write`.

| Database permission | Admin | Staff |
| --- | --- | --- |
| dashboard:read, product:read, inventory:read, movement:read, pos:sell | Yes | Yes |
| sales:read:own, returns:process:own, returns:read:own | Yes | Yes, with ownership rules below |
| product:write, product:delete, inventory:write | Yes | No |
| sales:read:all, sales:export | Yes | No |
| returns:process:all, returns:read:all, returns:override | Yes | No |
| supplier:read, supplier:write, supplier:delete | Yes | No |
| reports:read, users:write, settings:write | Yes | No |

The runtime SQL role should have the grants described in `database/README.md`, including read access to the permission catalog, but no ability to alter that catalog. There is no role/permission editing endpoint.

Sessions have a default 30-minute idle timeout and 8-hour absolute timeout. Cookies are host-only, session-lifetime, HttpOnly, SameSite=Strict, path `/api`, and Secure by default. Login rotates the ID and CSRF token. Logout destroys server state and expires the cookie. **Any employee update or newer successful login invalidates older sessions for that account**, using the database `updated_at` version; fresh login is required. Suspension/reactivation cannot resurrect an old session. This also applies after an Admin edits their own profile/password.

## Implemented foundation

| Method and URL | Access | Request | Success data |
| --- | --- | --- | --- |
| GET /api/health | Public | None | `{"status":"ok"}` after verified connection and SELECT 1; generic 503 on dependency failure |
| GET /api/auth/csrf | Public, creates/reuses anonymous session | None | `{"csrf_token":"64-hex-characters"}` |
| POST /api/auth/login | Public + anonymous CSRF | `{email,password}` | `{user,permissions:[string],csrf_token}` |
| GET /api/auth/me | Active session | None | `{user,permissions:[string],csrf_token}` |
| POST /api/auth/logout | Active session + CSRF | **Empty body** | `{"logged_out":true}` |
| GET /api/users | Admin + users:write | Query: `q`, `role_code`, `status`, `page`, `per_page` | Paginated User list |
| GET /api/users/{id} | Admin + users:write | None | `{user}` |
| POST /api/users | Admin + users:write + CSRF | User creation fields below | 201 `{user}` |
| PATCH /api/users/{id} | Admin + users:write + CSRF | One or more editable User fields | `{user}` |
| DELETE /api/users/{id} | Admin + users:write + CSRF | **Empty body** | `{user}` with status `suspended`; retains row/history |

User response fields: `id`, `employee_code`, `name`, `email`, `role_code`, `status`, `phone`, `last_active_at` (nullable), `created_at`, `updated_at`. Permissions appear only in the authentication response alongside the user. Passwords, hashes and account-version fingerprints never appear.

User creation requires `employee_code` (nonblank, max 30 characters), `name` (nonblank, max 120), `email` (valid, max 254), `role_code` (`admin|staff`) and `password`. Optional `status` defaults to `active` (`active|suspended`); `phone` defaults to empty (max 40). Employee codes are explicitly supplied and unique; they are not generated by the API. Email is lowercased/trimmed and unique case-insensitively. Text is trimmed, valid UTF-8, and excludes control characters.

New passwords require at least 12 characters and at most 72 UTF-8 bytes without control characters. They are never trimmed. Argon2id is preferred when available, with bcrypt cost 12 as the compatible fallback. Existing valid hashes are verified and upgraded at login without imposing the new-account minimum on an existing password. Login input accepts 1–72 bytes. Omit `password` on PATCH to retain it; an empty password is an error. ID, timestamps, hashes and arbitrary permission fields are readonly. Admins cannot suspend/demote themselves. Database protection retains the last active Admin even outside the API. DELETE is repeatable for an already suspended employee.

Example creation shape (password deliberately omitted here; obtain it privately):

```json
{"employee_code":"EMP-003","name":"New Employee","email":"employee@voltix.test","role_code":"staff","status":"active","phone":""}
```

Add the required `password` property in the private request. A Staff request cannot create or promote any account, even if it submits an Admin ID or role.

Admin bootstrap is **CLI only**, using `backend/bin/init-admin.ps1` or stdin to `init-admin.php`. It has no HTTP URL. See the README for exact commands. Repeated setup preserves an existing active Admin unless `--reset-password` is explicit; resetting to the same password is a no-op. It refuses Staff promotion, suspended targets, and creation of another Admin when one already exists. Existing seeded hashes have no published usable password; explicitly initialize the chosen seeded Admin.

## Hossam: products and categories — implemented

| Method and URL | Permission | Request | Success data |
| --- | --- | --- | --- |
| GET /api/products | product:read | `q,category_id,supplier_id,status,stock_status,page,per_page` | Paginated Product list |
| GET /api/products/export | product:read | Same filters, no pagination | CSV of allowed Product fields |
| GET /api/products/{id} | product:read | None | `{product}` |
| POST /api/products | product:write | Product creation fields | 201 `{product}` |
| PATCH /api/products/{id} | product:write | Editable Product fields | `{product}` |
| DELETE /api/products/{id} | product:delete | Empty body | `{deleted:true,id}`; 409 when stock/history prevents deletion |
| GET /api/categories | product:read | `q,page,per_page` | Paginated `{id,name}` list |
| POST /api/categories | product:write | `{name}` | 201 `{category:{id,name}}` |
| PATCH /api/categories/{id} | product:write | `{name}` | `{category}` |
| DELETE /api/categories/{id} | product:write | Empty body | `{deleted:true,id}`; FK conflict if referenced |

Product creation requires `sku` (max 100), `name` (max 160), `category_id`, `price` (>0, <=1,000,000,000,000). Optional: `supplier_id` (nullable), `cost` (default `"0.00"`, same maximum), `low_stock_threshold` (integer >=0, default 5), `description` (text), `status` (`active|archived`, default active), `initial_stock` (integer 0–1,000,000, create only, default 0). Validate the entire payload, insert the product and its opening movement in one transaction when initial stock is supplied. PATCH cannot set stock, generated codes or initial_stock. Category names are nonblank and max 80 characters.

Product response: `id,product_code,sku,name,category_id,category_name,supplier_id,price,low_stock_threshold,description,status,stock,stock_status,created_at,updated_at`; Admin additionally receives `cost` and supplier details when authorized. Staff must not receive cost, cost-based inventory value or supplier contact data, including exports. `stock` is a signed integer from `voltix.product_inventory`; `stock_status` is `out|low|in-stock`. SKU/category uniqueness uses existing canonicalization. Archive products with history rather than deleting them.

## Hossam: inventory, purchasing and receiving — implemented

| Method and URL | Permission | Request | Success data |
| --- | --- | --- | --- |
| GET /api/inventory | inventory:read | Product filters + pagination | Paginated allowed Product/stock fields |
| GET /api/inventory/summary | inventory:read | Optional category_id | `{total_products,total_units,low_stock_count,out_of_stock_count,by_category:[{category_id,name,products,units}]}`; Admin additionally `inventory_value` and category value |
| GET /api/inventory/export | inventory:read | Same inventory filters | CSV without Staff cost/value data |
| GET /api/stock-movements | movement:read | `product_id,movement_type,actor_id,date_from,date_to,page,per_page` | Paginated Movement list |
| GET /api/stock-movements/export | movement:read | Same filters, no pagination | CSV Movement list |
| POST /api/inventory/initial | inventory:write | `{product_id,quantity,reason,reference?}` | 201 `{movement,stock}` |
| POST /api/inventory/adjustments | inventory:write | `{product_id,quantity_change,reason,reference?}` | 201 `{movement,stock}` |
| GET /api/stock-receipts | inventory:write | `supplier_id,date_from,date_to,page,per_page` | Paginated Receipt headers |
| GET /api/stock-receipts/{id} | inventory:write | None | `{receipt}` with items |
| POST /api/stock-receipts | inventory:write | `{supplier_id,delivery_reference?,items:[{product_id,quantity}]}` | 201 `{receipt}` after commit |

These stock-receipt endpoints cover the **existing purchasing/physical-receiving workflow**. There is no purchase-order, payable, supplier-payment, unit-purchase-price or invoice-line table in this schema. Do not invent those APIs or treat proposal approval as a completed purchase; a future purchasing expansion needs a separately reviewed design.

Initial quantity is 0–1,000,000 and must be the product's first movement. Adjustments are signed nonzero integers with absolute value <=1,000,000, a required nonblank reason (max 1000), and optional reference (max 200). The schema blocks negative results for adjustments. Movement responses: `id,product_id,movement_type,quantity_change,stock_before,stock_after,reason,reference,actor_id,actor_name,product_name,sku,occurred_at,recorded_at`, plus nullable source-line IDs. Movement types are `initial|adjust|receive|sale|return`; there is no delete movement or history edit endpoint.

Receipt response: `id,receipt_code,state,supplier_id,received_by_id,received_at,delivery_reference,items:[{id,product_id,quantity}]`. A receipt has 1–1000 distinct product lines, each quantity 1–1,000,000; reference max 200. Receiver is the authenticated employee. Assemble header + items, set state `posted`, then commit in one READ COMMITTED transaction. The existing trigger produces movements; never insert duplicate receiving movements. Client cannot set actor, state, code or timestamps. No draft API or posted-receipt mutation is exposed. Repeated physical-delivery references are permitted by the schema; HTTP retries can create another receipt, so automatic retries are unsafe without a future idempotency design.

## Hossam: suppliers and public requests — implemented

| Method and URL | Permission | Request | Success data |
| --- | --- | --- | --- |
| GET /api/suppliers | supplier:read | `q,status,page,per_page` | Paginated Supplier list |
| GET /api/suppliers/{id} | supplier:read | None | `{supplier}` |
| POST /api/suppliers | supplier:write | Supplier fields | 201 `{supplier}` |
| PATCH /api/suppliers/{id} | supplier:write | Editable Supplier fields | `{supplier}` |
| DELETE /api/suppliers/{id} | supplier:delete | Empty body | `{deleted:true,id}`; 409 when referenced |
| POST /api/supplier-requests | **Public**; no cookie authorization or CSRF dependency | Public proposal fields | 201 `{request_code,status:"Pending",submitted_at}` only |
| GET /api/supplier-requests | supplier:write | `q,status,request_type,page,per_page` | Paginated SupplierRequest list |
| GET /api/supplier-requests/{id} | supplier:write | None | `{request}` |
| POST /api/supplier-requests/{id}/review | supplier:write | `{decision:"Approved"|"Rejected",supplier_id?}` | `{request,supplier}`; supplier null on rejection |

Supplier fields: required nonblank `name` (max 120); optional `contact_person` (100), `phone` (40), `email` (254; empty or valid), `address` (500), `status` (`active|inactive`). Response adds `id,supplier_code,created_at,updated_at`. Preserve normalized name uniqueness; email/phone matching can identify several supplier candidates, not a guaranteed unique company.

Public proposal requires `request_type` (`supplier|products`), `company_name` (120), `contact_person` (100), valid `email` (254), `phone` (30, schema canonical phone rules), `address` (500); optional `notes` (2000). For products, also require `product_name` (160), `category_name` (80), `quantity` (1–1,000,000), `offered_unit_price_egp` (>0 and <=1,000,000,000), `expected_delivery_date` (valid date, today or later in Cairo). These product fields must be absent for a supplier application. Offer prices are explicitly EGP; no currency conversion is inferred.

Admin request responses include all proposal fields plus `id,request_code,status,supplier_id,submitted_at,reviewed_at,reviewed_by_id`. Status values are exactly `Pending|Approved|Rejected`. Public callers cannot enumerate/read submissions or supply status, supplier links or review metadata. Apply public form abuse limits at hosting; do not add supplier login accounts.

Review locks the Pending request. Approval links an explicitly chosen existing supplier or creates one from the proposal when unambiguous, and updates the review in the same transaction. Ambiguous matches return 409 for Admin resolution. Rejection disallows supplier_id. Reviewer and review time come from the server/trigger. Review is final; approval changes neither stock nor products, and failed supplier creation leaves the request Pending.

## Hossam: store settings — implemented

| Method and URL | Permission | Request | Success data |
| --- | --- | --- | --- |
| GET /api/settings | pos:sell | None | `{settings}` with operational store/receipt settings |
| PATCH /api/settings | settings:write | One or more editable settings | `{settings}` |

Settings fields follow the existing singleton: `store_name` (required nonblank, max 160), `store_branch` (160), `store_phone` (40), `store_email` (254, empty or valid), `store_address` (500), `store_tax_id` (80), `currency_symbol` (nonblank, 10), `tax_rate` ("0.00"–"100.00"), `receipt_header` (500), `receipt_footer` (1000), `auto_print`, `scan_sound`, `low_stock_threshold` (integer >=1), `prevent_negative_stock`, `auto_deduct_stock`. Response adds `updated_at`; singleton ID is not writable. Staff needs these operational settings for POS, and cannot modify them. Product thresholds remain independent; historical sales retain their saved tax/currency/stock-policy snapshots.

Prototype browser backup/import/reset buttons have **no shared-database endpoint** in this contract. Their browser data formats omit canonical records, and the schema deliberately protects history from deletion/truncation. Operational backup/restore belongs to a separately reviewed database-admin procedure, not a settings JSON reset endpoint.

## Yahia: POS and sales — implemented

POS uses product reads, operational settings, and **POST /api/sales**. There is one sale/checkout mechanism and no second authentication or sale store.

| Method and URL | Permission/scope | Request | Success data |
| --- | --- | --- | --- |
| POST /api/sales | pos:sell | Checkout fields below | 201 `{sale}` after commit |
| GET /api/sales | sales:read:all **or** sales:read:own with scope | `q,date_from,date_to,payment_method,status,cashier_id,returnable_only,page,per_page` | Paginated Sale summaries |
| GET /api/sales/export | sales:export | Same filters, no pagination | CSV of visible sales |
| GET /api/sales/{id} | Same read scope | None | `{sale}` with lines and linked return summaries |
| GET /api/sales/{id}/receipt | Same read scope | None | `{sale,store}` for receipt rendering; no server HTML/printing |

Checkout fields: required `items:[{product_id,quantity}]` and `payment_method` (`cash|card`); optional `customer_name` (200), `note` (1000), `discount_type` (`none|percent|fixed`, default none), `discount_value` (decimal, default "0.00"), `amount_tendered` (cash required; card omitted). Use 1–1000 distinct product lines, quantities 1–1,000,000. Discount before tax; Staff discount <=10% (including fixed equivalents), Admin percent <=100%, fixed discount <=subtotal. Tender must cover the resulting total; card tender is set to total by the database. Card payment is recorded, with no gateway or real money movement.

Caller cannot supply cashier, line prices, names/SKUs, tax, totals, change, state, code, timestamps, currency or stock-policy snapshots. Use authenticated cashier ID. Insert draft header + lines, update state to posted, commit, then return. The existing triggers calculate current-price/tax/discount totals and stock movements. Never manually deduct stock again. Failed checkout rolls back the complete document.

Sale response follows `voltix.sale_summary`: `id,sale_code,state,sold_at,cashier_id,cashier_name,customer_name,note,discount_type,discount_value,subtotal,discount_amount,tax_rate,tax_amount,total,currency_symbol,payment_method,amount_tendered,change_due,items_count,units_sold,refunded_total,net_total,status`. Detail adds `items:[{id,product_id,product_name,sku,unit_price,quantity,line_total,returned_quantity,returnable_quantity}]` and linked return summaries. Status is `completed|partially_returned|fully_returned`. Returnable/summed quantities must fit a safe JSON integer before serialization.

**Staff scope must be applied in SQL to lists, details, receipt reads and summary calculations:** `cashier_id = authenticated user ID AND sold_at >= CURRENT_TIMESTAMP - INTERVAL '7 days' AND sold_at <= CURRENT_TIMESTAMP`. Staff cannot widen this using date/cashier filters; contradictory cashier_id is rejected with 403. Inaccessible sale IDs return 404. Admin uses `sales:read:all`. Do not pass both read permissions as an AND requirement to the router. Resolve the all/own alternative and enforce ownership in the module service. Posted sales are immutable; corrections use returns. Retrying checkout automatically is unsafe until a persisted idempotency mechanism is separately designed.

Checkout locks the settings row and requested products in ascending product ID order, then reads current ledger balances in a fresh READ COMMITTED statement. Insufficient stock returns HTTP 409 with `INSUFFICIENT_STOCK`, including when `prevent_negative_stock` is disabled. Checkout requires `auto_deduct_stock` to be enabled so every successful sale consumes the units it validated. A disabled setting returns HTTP 409 with `CONSTRAINT_VIOLATION`. Inventory adjustment, receiving and checkout use the same product locks and ledger.

## Yahia: returns and refunds — implemented

| Method and URL | Permission/scope | Request | Success data |
| --- | --- | --- | --- |
| GET /api/returns | returns:read:all **or** returns:read:own | `sale_id,date_from,date_to,processed_by_id,page,per_page` | Paginated Return summaries |
| GET /api/returns/{id} | Same read scope | None | `{return}` with items |
| GET /api/returns/{id}/receipt | Same read scope | None | `{return,store}` for refund receipt |
| POST /api/returns | returns:process:all **or** returns:process:own, eligible sale | Return fields below | 201 `{return,sale}` after commit |

Return fields: `sale_id`, `refund_method` (`cash|card`), `items:[{sale_item_id,quantity,reason,restock}]`; optional `note` (1000), `override_return_window` (boolean, default false). One to 1000 distinct original-sale lines; quantity 1–1,000,000 and <=remaining returnable units. Reason is exactly `Defective|Wrong item|Customer changed mind|Damaged in store|Other`; restock is an explicit boolean. Preserve the existing editable restock choice; confirm resale suitability in the UI/service. The trigger disables restocking for archived products.

Use `GET /api/sales?returnable_only=true` for sales the employee can refund within the normal return window. This filter requires return-processing permission and excludes fully returned sales. Read the selected sale's detail to find lines with positive `returnable_quantity`. An Admin handling an older sale can look it up in ordinary sale history and request an authorized override.

Caller cannot set processor, sale_id per line, product/price snapshots, refund totals, state, timestamps or generated code. Resolve line sale_id from the validated header. Staff can return **only their own sales within seven days**. Admin normally has a fourteen-day return window; overriding it additionally requires `returns:override`. Staff cannot set override true. Return reads with own permission restrict `processed_by_id` to the caller; unlike sale visibility, own processed return history has no additional seven-day read cutoff. Requests cannot use another processor's ID to widen this scope.

Refund is part of the return, with no independent payment/refund mutation endpoint. Assemble draft return + lines and post inside one transaction. Existing triggers lock the original sale, prevent duplicate-unit returns, calculate prorated refunds and reconcile final rounding cents to the original paid balance, then create selected restock movements. Return only after commit.

Return response follows `voltix.return_summary`: `id,return_code,state,sale_id,sale_code,processed_by_id,processed_by_name,returned_at,refund_method,total_refund,override_return_window,note,currency_symbol,items_count,units_returned`. Detail adds `items:[{id,sale_item_id,product_name,sku,quantity,reason,restock,refund_amount}]`. The related sale summary reflects the new refund/return state. Posted returns and calculated refunds are immutable.

For safe partial-return retries, read the `X-Sale-Version` header from the sale detail or sale receipt. Send that value on `POST /api/returns` and reuse it for retries of that operation. Posting compares the version under the original sale's row lock. A stale version returns HTTP 409 with `TRANSACTION_CONFLICT` and creates no document. The version counts units returned, including zero-value refunds. An unversioned request also receives 409 if the same processor already posted the same sale lines, quantities, reasons, refund method, note and override choice. The comparison ignores line order and restock flags because the trigger can change restocking for archived products. For a deliberate second matching return, refresh the sale and submit its current version. Sale quantity and paid-balance caps apply to every request.

Receipt data combines immutable transaction prices, currency, tax and employee names with the current store contact details, receipt text and print preference. Staff can see remaining quantities on their own eligible sales and the linked summaries of returns they personally processed.

## Yahia: dashboard and reports — implemented

| Method and URL | Permission/scope | Query | Success data |
| --- | --- | --- | --- |
| GET /api/dashboard | dashboard:read | `date_from,date_to` | `{sales_count,gross_sales,refunds,net_sales,units_sold,low_stock_count,out_of_stock_count,recent_sales,stock_by_category}`; Admin additionally inventory_value |
| GET /api/reports/summary | reports:read | `date_from,date_to` | `{sales_count,gross_sales,refunds,net_sales,average_sale,units_sold}` |
| GET /api/reports/sales-trend | reports:read | `date_from,date_to,group_by:day|month` | `{items:[{period,sales_count,gross_sales,refunds,net_sales}]}` |
| GET /api/reports/products | reports:read | `date_from,date_to,page,per_page` | Paginated `{product_id,product_name,sku,units_sold,gross_sales,refunds,net_sales}` |
| GET /api/reports/cashiers | reports:read | `date_from,date_to,page,per_page` | Paginated `{cashier_id,cashier_name,sales_count,gross_sales,refunds,net_sales}` |
| GET /api/reports/inventory | reports:read | `category_id,page,per_page` | Paginated `{product_id,sku,name,stock,cost,inventory_value}` |
| GET /api/reports/{type}/export | reports:read | Same applicable filters | CSV; type enum `summary|sales-trend|products|cashiers|inventory` |

Staff dashboard sales and recent transactions use the same own-ID/seven-day restriction as sales. Staff refunds include only returns against those visible sales; return dates also respect the selected reporting interval. Stock quantities/status are visible, while costs, inventory values, supplier contacts, storewide financial totals and other cashiers' activity are omitted. Admin reports use canonical PostgreSQL facts, without browser fixtures/mirrors.

Financial reporting uses **period cash flow**: sales grouped by sold_at and refunds grouped by returned_at, with net_sales = gross_sales - refunds. Product/cashier refund rows attribute returns to the original product/cashier but filter by return date. Average sale = gross_sales / sales_count, or "0.00" for no sales. A sale detail's net_total instead subtracts lifetime refunds on that sale; do not confuse it with period net sales. Avoid multiplying header totals by joining all lines without grouping. CSV exports must escape quotes, newlines and spreadsheet formula prefixes, use only authorized fields, and enforce reasonable export limits.

The dashboard also returns `total_products`, `total_units` and up to eight `low_stock_products` from the active catalog. Category totals and inventory value use the posted stock ledger and current costs. The five most recent eligible sales use the selected sales dates. The Admin inventory report includes archived product balances. Product reports allocate each sale's paid amount across its lines in proportion to their recorded line totals, reconciling rounding cents to the header. Product and cashier rows group by stable ID and display current catalog or employee names. CSV exports accept the report's filters and return HTTP 422 with `EXPORT_LIMIT` above 10,000 matching rows.

## Integration rules for both owners

1. Register actual endpoints in `backend/routes.php`; leave unrelated planned modules unregistered. `Router::add()` defaults to authenticated, CSRF-protected writes. `permissions` requires **every** listed permission; `roles: ['admin']` can additionally restrict administrative routes. Literal routes such as `/sales/export` take precedence over `{id}` routes.
2. Use `$context->request->json()` / `$context->request->query`, `$context->params`, and the server-loaded `$context->user`. Use `Validator` for allowlists, IDs, text, enums, bounded integers, decimal strings, dates, booleans and nonempty arrays; add module-specific validation. Never trust actor fields from the payload.
3. Reuse `$services->connection()` and prepared SQL with explicitly qualified `voltix.*` tables/views. Use distinct named placeholders when a value occurs more than once; native PDO prepares do not support reused named parameters reliably. Runtime TLS remains verify-full.
4. Use `Transaction::run($pdo, $operation)` for writes. It enforces READ COMMITTED, bounded local lock/query timeouts, commit-before-success and rollback on errors/deferred commit failures. Nested transactions deliberately throw; compose work inside the callback's connection. Acquire competing product locks in ID order and follow existing document posting triggers.
5. Add authorization, ownership and projection checks in module services as well as route permissions. For writes, recheck the actor inside the transaction when account changes could race with the operation. Database actor IDs provide attribution, not proof of authentication.
6. Return `JsonResponse::success(...)`; throw fixed-message `ApiException`s for expected failures. `Application` translates PDO SQLSTATE errors safely, while the public controller sanitizes unexpected exceptions. Do not log bodies, passwords, hashes, SQL parameters or native database exceptions.
7. Add business tests to the disposable-cluster workflow. Production bootstrap has no test DSN, test endpoint or insecure-database fallback. Never load schema/seed/verify against the hosted review database as an ordinary backend test.

Frontend integration must use the authenticated employee, PostgreSQL IDs and these API response shapes. Browser demo identities and records cannot authenticate against the backend.
