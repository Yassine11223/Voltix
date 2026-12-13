# Voltix architecture and MVC responsibilities

Voltix separates all 57 API route actions into eight dedicated PHP controllers.
The browser views, business services, repositories, SQL rules, and existing API
contracts remain in their existing layers. This document maps those real
responsibilities and shows how to demonstrate them.

## Architecture overview

Voltix implements MVC separation within a layered browser/PHP API application.
HTML and vanilla JavaScript provide the browser
interface. JavaScript adapters send same-origin HTTP requests to the PHP API.
PHP services, repositories, and query classes access PostgreSQL, where constraints
and transactional triggers also enforce business rules.

PHP controllers interpret HTTP input, call model operations, and select JSON or
CSV responses. Route registration binds their methods to existing endpoints;
it contains no feature action bodies. Voltix uses plain PHP, without an MVC framework.
The visible views are HTML pages and JavaScript render functions, rather than
PHP-rendered page templates.

For local development, [backend/dev-router.php](../backend/dev-router.php) serves
the allowlisted frontend files and forwards API requests to
[backend/public/index.php](../backend/public/index.php). A request for an HTML page
and its later API requests are separate requests. Loading a page does not mean a
PHP action rendered its HTML.

## MVC mapping to actual code

| Role | Actual files, classes, and functions | Responsibility |
| --- | --- | --- |
| MODEL: catalog | [ProductService](../backend/src/Products/ProductService.php), [ProductRepository](../backend/src/Products/ProductRepository.php), [ProductInput](../backend/src/Products/ProductInput.php) | `ProductService::list()`, `get()`, `create()`, `update()`, and `delete()` coordinate catalog operations; `ProductInput::create()` and `update()` validate input; repository methods execute persistence queries. |
| MODEL: inventory and suppliers | [InventoryService](../backend/src/Inventory/InventoryService.php), [SupplierService](../backend/src/Suppliers/SupplierService.php), [SupplierRepository](../backend/src/Suppliers/SupplierRepository.php), [SettingsService](../backend/src/Settings/SettingsService.php) | Stock operations, supplier workflows, settings, and their persistence rules. |
| MODEL: accounts | [AuthService](../backend/src/Auth/AuthService.php), [EmployeeService](../backend/src/Users/EmployeeService.php), [UserRepository](../backend/src/Users/UserRepository.php), [PostgresUsers](../backend/src/Users/PostgresUsers.php) | `AuthService::login()` and `current()` implement account verification and current-user checks. Employee services use the repository interface; `PostgresUsers` supplies SQL persistence. |
| MODEL: commerce | [Posting](../backend/src/Commerce/Posting.php), [PostingInput](../backend/src/Commerce/PostingInput.php), [Documents](../backend/src/Commerce/Documents.php), [Reporting](../backend/src/Commerce/Reporting.php), [Transaction](../backend/src/Database/Transaction.php) | `Posting::checkout()` and `refund()` implement sales/returns orchestration. Documents and reports read saved records; `Transaction::run()` manages commit/rollback. |
| MODEL: database business rules | [database/schema.sql](../database/schema.sql) | `prepare_sale()`, `prepare_return()`, `guard_stock_movement()`, and `post_stock_movements()` enforce posting, financial snapshots, eligibility, and ledger rules. The `product_inventory` SQL view derives stock balances. |
| VIEW: page structure | [index.html](../index.html), [products.html](../pages/products.html), [pos.html](../pages/pos.html), [returns.html](../pages/returns.html), and the other existing workspace pages | HTML provides the forms, tables, navigation containers, and receipt/dialog containers. |
| VIEW: dynamic presentation | [products.js](../js/products.js), [pos.js](../js/pos.js), [returns.js](../js/returns.js), [receipt.js](../js/receipt.js), [app.js](../js/app.js) | Product `render()`/`renderFilters()`, POS `renderProducts()`/`renderCart()`, return `renderItems()`/`renderHistory()`, and `renderReceipt()` turn state into presentation. `VoltixNavigation.render()` renders the hierarchical sidebar. |
| CONTROLLER: PHP actions | [Controllers](../backend/src/Controllers), especially [ProductController](../backend/src/Controllers/ProductController.php), [AuthController](../backend/src/Controllers/AuthController.php), and [CommerceController](../backend/src/Controllers/CommerceController.php) | Methods receive `Context`, parse request data, invoke model operations, and return `JsonResponse` or `CsvResponse`. The route files register bound controller methods; request handling resides in the controllers. |
| CONTROLLER: browser input | [products.js](../js/products.js), [pos.js](../js/pos.js), [returns.js](../js/returns.js), [auth.js](../js/auth.js) | `saveProduct()`, `confirmProductAction()`, `completeSale()`, `submit()`, and `handleSignIn()` handle user actions, invoke adapters, and coordinate feedback/rendering. |

The following components connect these roles:

- [Application](../backend/src/Application.php), [Router](../backend/src/Http/Router.php),
  and the public entry point provide front-controller infrastructure.
  `Application::dispatch()` delegates to `Router::dispatch()`, which selects an
  action and applies authentication, permissions, and CSRF checks before calling
  it. The router supplies shared dispatch infrastructure; controller methods do the
  feature-specific input orchestration.
- [backend/bootstrap.php](../backend/bootstrap.php) wires shared authentication
  and CSRF callbacks. [Services](../backend/src/Services.php) constructs the
  existing services and supplies a shared, lazy database connection/session.
- [inventory-store.js](../js/inventory-store.js) and
  [pos-store.js](../js/pos-store.js) adapt browser state and form values to API
  payloads. Their in-memory state is derived from API responses; it is not a
  second authoritative business database.
- [api.js](../js/api.js) provides the HTTP transport, same-origin cookies, CSRF
  headers, and structured response/error handling.
- [JsonResponse](../backend/src/Http/JsonResponse.php) and
  [CsvResponse](../backend/src/Http/CsvResponse.php) format API representations.
  `JsonResponse::success()` constructs a response, and `send()` emits it from
  the public entry point. The browser renders the visible interface afterward.

### Controller coverage

[backend/routes.php](../backend/routes.php) registers the base endpoints and calls
[Commerce\Routes::register()](../backend/src/Commerce/Routes.php). Both use PHP
first-class callables such as `$products->create(...)`, which bind the actual
controller method as a closure accepted by the existing router. These callables
do not retain the former inline action bodies.

| Controller | Registered actions | Request responsibilities |
| --- | --- | --- |
| [HealthController](../backend/src/Controllers/HealthController.php) | 1: `index()` | Run the existing health probe and select its JSON response. |
| [AuthController](../backend/src/Controllers/AuthController.php) | 4: `csrf()`, `login()`, `me()`, `logout()` | Parse login input, expose safe identity/token data, and invoke existing authentication/session operations. |
| [UserController](../backend/src/Controllers/UserController.php) | 5: `index()`, `show()`, `create()`, `update()`, `delete()` | Read account request data and select responses; DELETE still suspends through `EmployeeService::update()`. |
| [ProductController](../backend/src/Controllers/ProductController.php) | 10: `index()`, `export()`, `show()`, `create()`, `update()`, `delete()`, `categories()`, `createCategory()`, `updateCategory()`, `deleteCategory()` | Handle catalog/category input, status/Location headers, and role-dependent CSV presentation. |
| [InventoryController](../backend/src/Controllers/InventoryController.php) | 10: `index()`, `export()`, `summary()`, `movements()`, `movementExport()`, `initial()`, `adjust()`, `receipts()`, `receipt()`, `receive()` | Adapt stock/receiving requests and format JSON or CSV; the existing model performs postings. |
| [SupplierController](../backend/src/Controllers/SupplierController.php) | 9: `index()`, `show()`, `create()`, `update()`, `delete()`, `submitPublic()`, `requests()`, `request()`, `review()` | Handle supplier CRUD and public/admin request workflows using the existing service. |
| [SettingsController](../backend/src/Controllers/SettingsController.php) | 2: `show()`, `update()` | Read request data, invoke settings operations, and return JSON. |
| [CommerceController](../backend/src/Controllers/CommerceController.php) | 16: `checkout()`, `sales()`, `salesExport()`, `createReturn()`, `returns()`, `sale()`, `saleReceipt()`, `refund()`, `refundReceipt()`, `dashboard()`, `summary()`, `salesTrend()`, `products()`, `cashiers()`, `inventory()`, `reportExport()` | Handle commerce input, saved-document callbacks, version/Location headers, and report/export responses. |

Controllers receive the existing `Services` container and retain lazy service and
connection creation. Constructing/registering them does not open a database or
start a session. No controller contains SQL or implements financial/stock rules.

## Architecture and request flow

```mermaid
flowchart LR
    subgraph browser["Browser presentation"]
        view["VIEW: HTML pages and JavaScript render functions"]
        events["CONTROLLER: frontend event handlers"]
        adapter["Client adapters: inventory-store.js, pos-store.js, api.js"]
    end
    subgraph php["PHP API"]
        front["public/index.php and Application::dispatch()"]
        router["Router::dispatch(): authentication, permissions, CSRF"]
        registration["Route tables: bound methods, unchanged security metadata"]
        actions["CONTROLLER: 57 actions in 8 PHP controller classes"]
        model["MODEL: services and query classes"]
        persistence["Repositories and direct PDO queries"]
        response["JsonResponse / CsvResponse emitted by public/index.php"]
    end
    db[("PostgreSQL: tables, SQL views, constraints, triggers")]
    view -->|"User input"| events
    events --> adapter
    adapter -->|"Same-origin HTTP request"| front
    front --> router
    registration -.->|"Registers actions"| router
    router -->|"Context: request, authenticated actor, route parameters"| actions
    actions --> model
    model --> persistence
    persistence --> db
    db -->|"Data and rule outcomes"| persistence
    persistence --> model
    model --> actions
    actions --> response
    response -->|"JSON or CSV response"| adapter
    adapter -->|"State and saved records"| view
```

This is the normal successful business-request flow. Shared authentication also
uses model services; its internal calls and error paths are simplified in the
diagram. JSON data can update the visible view, while CSV responses become
downloads. PostgreSQL SQL views belong to the data/model layer and are different
from MVC user-interface views.

## Example 1: product CRUD

The Products page loads the shared API client, application shell, inventory
adapter, and product module through its existing script tags.

| Operation | Existing frontend path | API route | PHP controller | Model path |
| --- | --- | --- | --- | --- |
| Create | `saveProduct()` calls `VoltixInventory.addProduct()` | `POST /api/products` | `ProductController::create()` | `ProductService::create()` calls `ProductRepository::create()` |
| Read | Adapter `refresh()` retrieves the list; `getProductById()` reads the page's API-derived state | `GET /api/products`; a separate `GET /api/products/{id}` endpoint also exists | `ProductController::index()` / `show()` | `ProductService::list()` / `get()` call `ProductRepository::listRows()` / `find()` |
| Update | `saveProduct()` calls `VoltixInventory.updateProduct()` | `PATCH /api/products/{id}` | `ProductController::update()` | `ProductService::update()` calls `ProductRepository::update()` |
| Delete | `confirmProductAction()` calls `VoltixInventory.deleteProduct()` after confirmation | `DELETE /api/products/{id}` | `ProductController::delete()` | `ProductService::delete()` calls `ProductRepository::delete()` |

For a successful create operation:

1. In `js/products.js`, `saveProduct()` reads the form and asks the adapter to
   add the product. It does not execute SQL.
2. In `js/inventory-store.js`, `productFields()` resolves the category and
   prepares the API field names and decimal strings. A missing category can be
   created first through a separate category API request. `addProduct()` then
   posts the product payload through the API client.
3. The PHP router applies the existing `product:write` permission and CSRF checks.
   The route is bound in `backend/routes.php`; `ProductController::create()` reads JSON and invokes
   `ProductService::create()` with the authenticated actor.
4. The model validates fields/references, rechecks the actor inside
   `Transaction::run()`, and calls `ProductRepository::create()`. PostgreSQL
   applies constraints such as SKU uniqueness. Supplied initial stock uses a
   ledger movement; normal product edits do not overwrite a stock column.
5. The controller returns `JsonResponse::success()` with status 201, the saved
   product, and its Location header. The public entry point sends the response.
6. Adapter `write()` calls `refresh()` to reload API-derived state. The product
   handler calls `renderFilters()` and `render()` to update the visible view.

Deletion remains subject to foreign-key/history restrictions. The existing
`archiveProduct()` adapter operation updates product status through PATCH as a
separate alternative. This documentation does not change either behavior.

## Example 2: POS checkout and stock update

1. In `js/pos.js`, `completeSale()` collects the cart, discount, and payment
   input, prevents duplicate submission, and calls
   `VoltixPOSStore.checkoutSale()` in `js/pos-store.js`.
2. The adapter builds `POST /api/sales`. It sends product IDs, quantities,
   discount instructions, and payment information. The client's preview total
   is not submitted as the authoritative sale total.
3. The PHP router requires authentication, `pos:sell`, and CSRF. The registered
   `CommerceController::checkout()` method rejects unexpected query
   fields, parses the item objects, and calls `Posting::checkout()`. It also
   supplies a callback to `Documents::createdSale()` for the saved document.
4. `Posting::checkout()` validates through `PostingInput::checkout()` and uses
   `Transaction::run()`. Inside the transaction, `ActorGuard::require()` rechecks
   the actor, settings are locked, and `Posting::checkProducts()` locks products
   in ID order and checks availability. The model inserts a draft sale and its
   lines, then changes the sale state to posted.
5. In `database/schema.sql`, the `sales_prepare` trigger calls `prepare_sale()`
   to snapshot product prices, calculate totals/tax, and apply posting rules.
   The `sales_post` trigger calls `post_stock_movements()`, which inserts a
   negative stock movement for each sold line when stock deduction is enabled.
   `guard_stock_movement()` validates those movements and records balances.
6. Stock is derived by the `product_inventory` SQL view from the movement
   ledger. The application does not maintain a separate editable product-stock
   column. These database rules are part of the authoritative model.
7. `Documents::createdSale()` reads the posted document through the same
   connection inside the posting callback. `Transaction::run()` commits before
   the controller's success response is returned. Exceptions, including commit
   failures, cause rollback while the transaction remains active.
8. The controller returns status 201 and the sale Location header. The browser
   adapter refreshes state; `completeSale()` clears the successful cart and
   loads the saved receipt. `showReceipt()` and `renderReceipt()` in
   `js/receipt.js` display the saved transaction.

Browser totals are previews. Posted prices, tax, sale totals, and stock changes
come from the backend/database. Returns follow the same separation of input,
model operations, and presentation: `CommerceController::createReturn()` calls `Posting::refund()`
and its saved-document callback; database return/posting rules govern refunds
and eligible restocking.

## How MVC and layering coexist

Layering describes dependencies: browser presentation and transport call the
PHP HTTP boundary, which invokes business services and persistence. MVC describes
responsibilities within that arrangement: the View displays state, Controller
functions interpret input and coordinate work, and the Model owns business
operations and authoritative data.

A model can span several services, repositories, and database rules. An MVC
responsibility does not have to occupy one folder or one PHP class. In Voltix,
dedicated PHP controller methods perform API controller work, frontend event handlers perform
browser interaction control, and JavaScript render functions perform view work.
The controller returns data representations; it does not render the HTML page.

`Documents::saleExport()` and `Reporting::export()` return arrays containing
ordered `columns` and `rows`. `CommerceController::salesExport()` and
`reportExport()` construct `CsvResponse` and choose the existing filenames.
Column metadata remains beside the query projections; HTTP response creation,
CSV escaping, content type, and download headers belong to the presentation
boundary. Product/inventory/movement CSV responses are also built in controllers.

## Current boundaries and limitations

- The application uses client-rendered HTML/JavaScript views, without PHP page
  templates or a framework-managed view renderer. API controllers return JSON
  or downloadable CSV; the browser renders the visible pages.
- Browser modules such as `js/products.js` combine event handling and rendering
  in one module. The mapping is by function responsibility, not strict
  one-file-per-MVC-role organization.
- Persistence is not uniformly behind repositories. Commerce query/posting
  classes and some other services use PDO directly.
- Existing models still use HTTP-oriented `ApiException` errors and authorization
  helpers, and `AuthService` depends on a session interface. This extraction does
  not turn the model into a framework-independent domain library.
- Menu visibility and browser permission checks guide the interface. Backend
  route/service checks remain the authorization boundary.

The defensible claim is that Voltix implements an explicit application-wide PHP
controller layer, an authoritative business/data model, and browser-rendered
views within a layered client/server design. The evidence is the request-handling
code and its dependency boundaries, rather than class/folder names alone. This
does not imply a formal MVC framework, complete domain isolation, or a guarantee
of how an examiner will allocate marks.

## College discussion walkthrough

Use the repository source for the walkthrough. A functional demonstration that
creates sales or products belongs in an independently verified disposable local
environment, not the shared Neon database.

1. Start at `pages/products.html` and its script tags. Identify the page as the
   view structure, then open `js/products.js` at `render()` to show how state
   becomes visible rows.
2. Open `saveProduct()` and follow its adapter call into
   `js/inventory-store.js`. Explain the distinction between a browser event
   handler and the PHP API action that receives its HTTP request.
3. Open the method bindings in `backend/routes.php`, then `ProductController::create()`.
   Show request parsing, model invocation, and response selection. Open `Router::dispatch()` to show
   where backend permission and CSRF checks precede the action.
4. Follow `ProductService::create()` into `ProductRepository::create()` and
   `Transaction::run()`. Point out that SQL and database constraints remain
   outside the product render function.
5. Trace checkout from `completeSale()` to `checkoutSale()`, the sales route
   binding, `CommerceController::checkout()`, `Posting::checkout()`, and the named triggers in `database/schema.sql`.
   Explain why an editable browser preview cannot directly set posted stock.
6. Finish with `Documents::createdSale()` and `renderReceipt()`. Show the
   return trip from authoritative saved data to a rendered view, then state
   the architectural limitations honestly.

A concise explanation for the examiner:

> Voltix implements MVC inside a layered browser and PHP API design.
> HTML pages and JavaScript render functions are the View. Browser event handlers
> coordinate interaction, and eight dedicated PHP controllers handle all 57 API actions. PHP services,
> repositories, and PostgreSQL business rules form the Model. Controllers invoke
> the Model and return data for the browser to render. We use plain PHP rather
> than a formal MVC framework.

## Regression evidence

The extraction starts from `origin/main` commit
`52ba2ae1f7e044bf4cf3d1ce0bf30e009a20ca4b`. The 57-route contract in
[foundation.php](../backend/tests/foundation.php) freezes the original methods,
paths, registration order, permissions, roles, public flags, and CSRF flags.
It verifies every registered handler is bound to the intended controller, lazy
construction, middleware order, malformed/empty body behavior, and auth/health
responses using in-memory doubles. Its export tests verify the data/presentation
boundary, empty CSV bytes, HEAD, role/filter rejection, exact values, formula
protection, and the existing 10,000-row export limit.

[commerce.php](../backend/tests/commerce.php) adds HTTP checks for all six commerce
CSV exports: exact column order, filenames, security/cache headers, HEAD, Staff
denial, and empty results. These additional HTTP assertions passed against the
original commerce handlers before they were moved, as well as after extraction.
The existing checkout/refund, rollback, concurrent posting, inventory, account,
supplier, and report assertions remain in place.

Validation commands from the repository root:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\check.ps1
node backend/tests/frontend-unit.cjs
powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\check.ps1 -Integration -Frontend
git diff --check
```

Integration/browser checks run only through the existing disposable-local runner.
It creates a fresh loopback PostgreSQL cluster, installs the unmodified schema,
and requires `TestDatabase` to verify the database name, address, and actual data
directory. The HTTP test server injects this connection instead of loading the
application's environment/bootstrap. These runs do not use Neon.

Final verification on 2026-12-14:

| Check | Result |
| --- | --- |
| PHP syntax | 69 files passed |
| Offline PHP | 94 core + 362 foundation + 23 health checks passed |
| Offline Node | 112 checks passed: 31 existing scheduling/security and 81 menu/visibility/mobile DOM checks |
| Local PostgreSQL/HTTP integration | 499 checks passed |
| Existing SQL verification | 95 assertions passed in the disposable cluster |
| Installed headless browser | 117 actual-browser and exact-data checks passed |

The Node menu tests use a simulated DOM; they are separate from the installed
browser suite. Browser coverage includes both roles, workspace pages, CRUD,
receiving, checkout, partial/full returns, reports/CSV downloads, session changes,
and network failures. It is automated regression evidence, not an exhaustive
manual visual review.
