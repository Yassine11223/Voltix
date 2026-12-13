# Voltix architecture and MVC responsibilities

This document describes the implementation at `origin/main` commit
`8fb359d56ca60defee55370bf13a592156053ba3`, including the self-referencing menu
merged in PR #14. It documents existing behavior; it does not introduce a new
architecture or change application code.

## Architecture overview

Voltix is a layered browser/PHP API application with identifiable Model, View,
and Controller responsibilities. HTML and vanilla JavaScript provide the browser
interface. JavaScript adapters send same-origin HTTP requests to the PHP API.
PHP services, repositories, and query classes access PostgreSQL, where constraints
and transactional triggers also enforce business rules.

The PHP controller responsibilities are implemented as route-action closures.
Voltix does not use a formal MVC framework or dedicated PHP controller classes.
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
| CONTROLLER: PHP route actions | [backend/routes.php](../backend/routes.php), [Commerce/Routes.php](../backend/src/Commerce/Routes.php) | Registered closures receive `Context`, read request data, invoke model operations, and return response objects. `Voltix\Commerce\Routes::register()` registers commerce actions; its enclosed closures perform the request handling. |
| CONTROLLER: browser input | [products.js](../js/products.js), [pos.js](../js/pos.js), [returns.js](../js/returns.js), [auth.js](../js/auth.js) | `saveProduct()`, `confirmProductAction()`, `completeSale()`, `submit()`, and `handleSignIn()` handle user actions, invoke adapters, and coordinate feedback/rendering. |

The following components connect these roles:

- [Application](../backend/src/Application.php), [Router](../backend/src/Http/Router.php),
  and the public entry point provide front-controller infrastructure.
  `Application::dispatch()` delegates to `Router::dispatch()`, which selects an
  action and applies authentication, permissions, and CSRF checks before calling
  it. The router is not the whole controller layer; the action closures do the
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
        actions["CONTROLLER: PHP route-action closures"]
        model["MODEL: services and query classes"]
        persistence["Repositories and direct PDO queries"]
        response["JsonResponse / CsvResponse emitted by public/index.php"]
    end
    db[("PostgreSQL: tables, SQL views, constraints, triggers")]
    view -->|"User input"| events
    events --> adapter
    adapter -->|"Same-origin HTTP request"| front
    front --> router
    router --> actions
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

| Operation | Existing frontend path | Existing API route | Model path |
| --- | --- | --- | --- |
| Create | `saveProduct()` calls `VoltixInventory.addProduct()` | `POST /api/products` | `ProductService::create()` calls `ProductRepository::create()` |
| Read | Adapter `refresh()` retrieves the list; `getProductById()` reads the page's API-derived state | `GET /api/products`; a separate `GET /api/products/{id}` endpoint also exists | `ProductService::list()` / `get()` call `ProductRepository::listRows()` / `find()` |
| Update | `saveProduct()` calls `VoltixInventory.updateProduct()` | `PATCH /api/products/{id}` | `ProductService::update()` calls `ProductRepository::update()` |
| Delete | `confirmProductAction()` calls `VoltixInventory.deleteProduct()` after confirmation | `DELETE /api/products/{id}` | `ProductService::delete()` calls `ProductRepository::delete()` |

For a successful create operation:

1. In `js/products.js`, `saveProduct()` reads the form and asks the adapter to
   add the product. It does not execute SQL.
2. In `js/inventory-store.js`, `productFields()` resolves the category and
   prepares the API field names and decimal strings. A missing category can be
   created first through a separate category API request. `addProduct()` then
   posts the product payload through the API client.
3. The PHP router applies the existing `product:write` permission and CSRF checks.
   The product route action in `backend/routes.php` reads JSON and invokes
   `ProductService::create()` with the authenticated actor.
4. The model validates fields/references, rechecks the actor inside
   `Transaction::run()`, and calls `ProductRepository::create()`. PostgreSQL
   applies constraints such as SKU uniqueness. Supplied initial stock uses a
   ledger movement; normal product edits do not overwrite a stock column.
5. The route action returns `JsonResponse::success()` with status 201, the saved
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
3. The PHP router requires authentication, `pos:sell`, and CSRF. The action
   registered by `Voltix\Commerce\Routes::register()` rejects unexpected query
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
   the action's success response is returned. Exceptions, including commit
   failures, cause rollback while the transaction remains active.
8. The action returns status 201 and the sale Location header. The browser
   adapter refreshes state; `completeSale()` clears the successful cart and
   loads the saved receipt. `showReceipt()` and `renderReceipt()` in
   `js/receipt.js` display the saved transaction.

Browser totals are previews. Posted prices, tax, sale totals, and stock changes
come from the backend/database. Returns follow the same separation of input,
model operations, and presentation: the return action calls `Posting::refund()`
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
PHP route closures perform API controller work, frontend event handlers perform
browser interaction control, and JavaScript render functions perform view work.
The route action returns data representations; it does not render the HTML page.

## Current boundaries and limitations

- Route registration and PHP action bodies share files. There is no dedicated
  PHP action-controller class layer or framework-managed view renderer.
- Browser modules such as `js/products.js` combine event handling and rendering
  in one module. The mapping is by function responsibility, not strict
  one-file-per-MVC-role organization.
- Persistence is not uniformly behind repositories. Commerce query/posting
  classes and some other services use PDO directly.
- `Documents::saleExport()` and `Reporting::export()` return `CsvResponse`
  objects. These methods mix query/model work with HTTP representation work,
  so the model/presentation boundary is not completely isolated.
- Menu visibility and browser permission checks guide the interface. Backend
  route/service checks remain the authorization boundary.

The defensible claim is that Voltix implements MVC responsibilities within a
layered client/server application. This document does not claim strict MVC
separation throughout the code or guarantee how an examiner will allocate the
five MVC marks. Documentation makes the existing design inspectable; it does
not itself refactor the limitations above.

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
3. Open the product route actions in `backend/routes.php`. Show request parsing,
   model invocation, and response selection. Open `Router::dispatch()` to show
   where backend permission and CSRF checks precede the action.
4. Follow `ProductService::create()` into `ProductRepository::create()` and
   `Transaction::run()`. Point out that SQL and database constraints remain
   outside the product render function.
5. Trace checkout from `completeSale()` to `checkoutSale()`, the sales route
   action, `Posting::checkout()`, and the named triggers in `database/schema.sql`.
   Explain why an editable browser preview cannot directly set posted stock.
6. Finish with `Documents::createdSale()` and `renderReceipt()`. Show the
   return trip from authoritative saved data to a rendered view, then state
   the architectural limitations honestly.

A concise explanation for the examiner:

> Voltix uses MVC responsibilities inside a layered browser and PHP API design.
> HTML pages and JavaScript render functions are the View. Browser event handlers
> and PHP route-action closures perform Controller work. PHP services,
> repositories, and PostgreSQL business rules form the Model. Controllers invoke
> the Model and return data for the browser to render. We use plain PHP rather
> than a formal MVC framework or dedicated PHP controller classes.
