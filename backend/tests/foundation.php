<?php

declare(strict_types=1);

// Offline tests: no .env, network, application database, or real credentials.
require_once dirname(__DIR__) . '/autoload.php';

use Voltix\Application;
use Voltix\Auth\Authorization;
use Voltix\Auth\NativeSession;
use Voltix\Auth\Passwords;
use Voltix\Config\SessionConfig;
use Voltix\Users\EmployeeInput;
use Voltix\Database\Errors;
use Voltix\Http\ApiException;
use Voltix\Http\Context;
use Voltix\Http\CsvResponse;
use Voltix\Http\JsonResponse;
use Voltix\Http\Request;
use Voltix\Http\Router;
use Voltix\Modules\ModuleSupport;
use Voltix\Validation\Validator;


/** In-memory doubles: these tests never load .env or connect to a database. */
final class RouteContractStatement extends PDOStatement
{
    public function __construct(private readonly mixed $value = 1, private readonly array $rows = []) {}
    public function fetchColumn(int $column = 0): mixed { return $this->value; }
    public function execute(?array $params = null): bool { return true; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
}
final class RouteContractConnection extends PDO
{
    public array $queries = [];
    public ?array $rows = null;
    public function __construct() {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        $this->queries[] = $query;
        if ($query !== 'SELECT 1') { throw new LogicException('Unexpected SQL in offline route tests.'); }
        return new RouteContractStatement();
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        if ($this->rows === null) { throw new LogicException('Business SQL is disabled in offline route tests.'); }
        return new RouteContractStatement(rows: $this->rows);
    }
}
final class RouteContractSession implements \Voltix\Auth\SessionStore
{
    public int $checks = 0;
    public int $destroyed = 0;
    public function csrfToken(): string { return str_repeat('a', 64); }
    public function verifyCsrf(string $token): void
    {
        $this->checks++;
        if (!hash_equals($this->csrfToken(), $token)) { throw new ApiException(403, 'CSRF_FAILED', 'Invalid CSRF token.'); }
    }
    public function identity(): ?array { return null; }
    public function establish(array $user): void {}
    public function destroy(): void { $this->destroyed++; }
}
function testApiRouteContracts(): void
{
    // Frozen from origin/main 52ba2ae before extraction: method, path, permissions, public, roles, CSRF.
    $expected = [
        ['POST', '/api/sales', ['pos:sell'], false, [], true],
        ['GET', '/api/sales', [], false, [], true],
        ['GET', '/api/sales/export', ['sales:export'], false, ['admin'], true],
        ['POST', '/api/returns', [], false, [], true],
        ['GET', '/api/returns', [], false, [], true],
        ['GET', '/api/sales/{id}', [], false, [], true],
        ['GET', '/api/sales/{id}/receipt', [], false, [], true],
        ['GET', '/api/returns/{id}', [], false, [], true],
        ['GET', '/api/returns/{id}/receipt', [], false, [], true],
        ['GET', '/api/dashboard', ['dashboard:read'], false, [], true],
        ['GET', '/api/reports/summary', ['reports:read'], false, ['admin'], true],
        ['GET', '/api/reports/sales-trend', ['reports:read'], false, ['admin'], true],
        ['GET', '/api/reports/products', ['reports:read'], false, ['admin'], true],
        ['GET', '/api/reports/cashiers', ['reports:read'], false, ['admin'], true],
        ['GET', '/api/reports/inventory', ['reports:read'], false, ['admin'], true],
        ['GET', '/api/reports/{type}/export', ['reports:read'], false, ['admin'], true],
        ['GET', '/api/health', [], true, [], true],
        ['GET', '/api/auth/csrf', [], true, [], true],
        ['POST', '/api/auth/login', [], true, [], true],
        ['GET', '/api/auth/me', [], false, [], true],
        ['POST', '/api/auth/logout', [], false, [], true],
        ['GET', '/api/users', ['users:write'], false, ['admin'], true],
        ['GET', '/api/users/{id}', ['users:write'], false, ['admin'], true],
        ['POST', '/api/users', ['users:write'], false, ['admin'], true],
        ['PATCH', '/api/users/{id}', ['users:write'], false, ['admin'], true],
        ['DELETE', '/api/users/{id}', ['users:write'], false, ['admin'], true],
        ['GET', '/api/products', ['product:read'], false, [], true],
        ['GET', '/api/products/export', ['product:read'], false, [], true],
        ['GET', '/api/products/{id}', ['product:read'], false, [], true],
        ['POST', '/api/products', ['product:write'], false, [], true],
        ['PATCH', '/api/products/{id}', ['product:write'], false, [], true],
        ['DELETE', '/api/products/{id}', ['product:delete'], false, [], true],
        ['GET', '/api/categories', ['product:read'], false, [], true],
        ['POST', '/api/categories', ['product:write'], false, [], true],
        ['PATCH', '/api/categories/{id}', ['product:write'], false, [], true],
        ['DELETE', '/api/categories/{id}', ['product:write'], false, [], true],
        ['GET', '/api/inventory', ['inventory:read'], false, [], true],
        ['GET', '/api/inventory/export', ['inventory:read'], false, [], true],
        ['GET', '/api/inventory/summary', ['inventory:read'], false, [], true],
        ['GET', '/api/stock-movements', ['movement:read'], false, [], true],
        ['GET', '/api/stock-movements/export', ['movement:read'], false, [], true],
        ['POST', '/api/inventory/initial', ['inventory:write'], false, [], true],
        ['POST', '/api/inventory/adjustments', ['inventory:write'], false, [], true],
        ['GET', '/api/stock-receipts', ['inventory:write'], false, [], true],
        ['GET', '/api/stock-receipts/{id}', ['inventory:write'], false, [], true],
        ['POST', '/api/stock-receipts', ['inventory:write'], false, [], true],
        ['GET', '/api/suppliers', ['supplier:read'], false, [], true],
        ['GET', '/api/suppliers/{id}', ['supplier:read'], false, [], true],
        ['POST', '/api/suppliers', ['supplier:write'], false, [], true],
        ['PATCH', '/api/suppliers/{id}', ['supplier:write'], false, [], true],
        ['DELETE', '/api/suppliers/{id}', ['supplier:delete'], false, [], true],
        ['POST', '/api/supplier-requests', [], true, [], false],
        ['GET', '/api/supplier-requests', ['supplier:write'], false, [], true],
        ['GET', '/api/supplier-requests/{id}', ['supplier:write'], false, [], true],
        ['POST', '/api/supplier-requests/{id}/review', ['supplier:write'], false, [], true],
        ['GET', '/api/settings', ['pos:sell'], false, [], true],
        ['PATCH', '/api/settings', ['settings:write'], false, [], true],
    ];
    $requiredControllers = ['HealthController', 'AuthController', 'UserController', 'ProductController',
        'InventoryController', 'SupplierController', 'SettingsController', 'CommerceController'];
    $connection = new RouteContractConnection();
    $session = new RouteContractSession();
    $services = new \Voltix\Services($connection, $session);
    $actor = null;
    $router = new Router(static function () use (&$actor): ?array { return $actor; },
        static fn (Request $request) => $session->verifyCsrf($request->header('X-CSRF-Token')));
    (require dirname(__DIR__) . '/routes.php')($router, $services);
    $routes = (new ReflectionProperty($router, 'routes'))->getValue($router);
    expect($connection->queries === [] && $session->checks === 0, 'route/controller construction is lazy');
    $actual = array_map(static fn (array $route): array => [
        $route['method'], $route['path'], $route['permissions'], $route['public'], $route['roles'], $route['csrf'],
    ], $routes);
    expect(count($actual) === 57 && $actual === $expected, 'all 57 routes retain original order, methods, paths and security metadata');
    foreach ($requiredControllers as $name) {
        expect(class_exists('Voltix\\Controllers\\' . $name), 'required controller exists: ' . $name);
    }
    foreach ($routes as $route) {
        $path = $route['path'];
        $name = match (true) {
            $path === '/api/health' => 'HealthController',
            str_starts_with($path, '/api/auth/') => 'AuthController',
            str_starts_with($path, '/api/users') => 'UserController',
            str_starts_with($path, '/api/products'), str_starts_with($path, '/api/categories') => 'ProductController',
            str_starts_with($path, '/api/inventory'), str_starts_with($path, '/api/stock-') => 'InventoryController',
            str_starts_with($path, '/api/supplier') => 'SupplierController',
            $path === '/api/settings' => 'SettingsController',
            default => 'CommerceController',
        };
        $owner = (new ReflectionFunction($route['handler']))->getClosureThis();
        $class = 'Voltix\\Controllers\\' . $name;
        expect($owner instanceof $class, $route['method'] . ' ' . $path . ' is bound to its controller');
    }
    $app = new Application(static fn () => null, $router);
    $fullActor = ['id' => '1', 'name' => 'Offline Actor', 'email' => 'offline@voltix.test', 'role_code' => 'admin',
        'status' => 'active', 'password_hash' => 'offline-only', 'updated_at' => '2026-01-01T00:00:00+00:00',
        'permissions' => array_values(array_unique(array_merge(['sales:read:all', 'returns:read:all', 'returns:process:all'],
            ...array_column($routes, 'permissions'))))];
    foreach ($routes as $route) {
        $path = str_replace(['{id}', '{type}'], ['1', 'summary'], $route['path']);
        if (!$route['public']) {
            $actor = null;
            $before = $session->checks;
            $response = $app->handle($route['method'], $path, ['Content-Type' => 'application/json'], '{');
            expect($response->status === 401 && $response->payload['error']['code'] === 'UNAUTHENTICATED'
                && $session->checks === $before, 'authenticate before CSRF/action: ' . $route['method'] . ' ' . $path);
            if ($route['permissions'] !== [] || $route['roles'] !== []) {
                $actor = array_replace($fullActor, ['role_code' => 'staff', 'permissions' => []]);
                $response = $app->handle($route['method'], $path, ['Content-Type' => 'application/json'], '{');
                expect($response->status === 403 && $response->payload['error']['code'] === 'FORBIDDEN',
                    'permission/role guard before action: ' . $route['method'] . ' ' . $path);
            }
        }
        if (!in_array($route['method'], ['GET', 'HEAD', 'OPTIONS'], true)) {
            $actor = $fullActor;
            if ($route['csrf']) {
                $response = $app->handle($route['method'], $path, ['Content-Type' => 'application/json'], '{');
                expect($response->status === 403 && $response->payload['error']['code'] === 'CSRF_FAILED',
                    'write keeps CSRF: ' . $route['method'] . ' ' . $path);
            }
            $response = $app->handle($route['method'], $path,
                ['Content-Type' => 'application/json', 'X-CSRF-Token' => $session->csrfToken()], '{');
            $code = $route['method'] === 'DELETE' || $path === '/api/auth/logout' ? 'UNEXPECTED_BODY' : 'INVALID_JSON';
            expect($response->status === 400 && $response->payload['error']['code'] === $code,
                'action preserves body parsing: ' . $route['method'] . ' ' . $path);
        }
    }
    expect($connection->queries === [], 'rejected requests never issue business SQL');
    $actor = array_replace($fullActor, ['role_code' => 'staff', 'permissions' => ['users:write']]);
    expect($app->handle('GET', '/api/users')->status === 403, 'users permission cannot bypass required Admin role');
    $actor = $fullActor;
    $response = $app->handle('GET', '/api/auth/csrf');
    expect($response->status === 200 && $response->payload === ['success' => true, 'data' => ['csrf_token' => $session->csrfToken()]],
        'anonymous CSRF response contract');
    $response = $app->handle('GET', '/api/auth/me');
    expect($response->status === 200 && $response->payload['data']['user']['id'] === '1'
        && !isset($response->payload['data']['user']['password_hash'])
        && $response->payload['data']['permissions'] === $fullActor['permissions']
        && $response->payload['data']['csrf_token'] === $session->csrfToken(), 'current-user response retains public fields, permissions and CSRF');
    $response = $app->handle('POST', '/api/auth/logout', ['X-CSRF-Token' => $session->csrfToken()]);
    expect($response->status === 200 && $response->payload === ['success' => true, 'data' => ['logged_out' => true]]
        && $session->destroyed === 1, 'logout accepts an empty body and preserves its response/session call');
    $response = $app->handle('GET', '/api/health');
    expect($response->status === 200 && $response->payload === ['success' => true, 'data' => ['status' => 'ok']]
        && $connection->queries === ['SELECT 1'], 'health retains its public probe/response contract using a PDO double');
    $before = $connection->queries;
    expect($app->handle('GET', '/api/not-a-route')->status === 404
        && $app->handle('PUT', '/api/health')->headers['Allow'] === 'GET, HEAD'
        && $connection->queries === $before, '404/405 retain lazy behavior and Allow headers');
}

/** Query models return data; controllers own HTTP/CSV presentation, including empty exports. */
function testExportPresentationBoundary(): void
{
    $connection = new RouteContractConnection();
    $session = new RouteContractSession();
    $actor = ['id' => '1', 'role_code' => 'admin', 'status' => 'active',
        'permissions' => ['sales:read:all', 'sales:export', 'reports:read']];
    $staff = ['id' => '2', 'role_code' => 'staff', 'status' => 'active',
        'permissions' => ['sales:read:own', 'sales:export', 'reports:read']];
    $router = new Router(static fn () => $actor, static fn () => null);
    (require dirname(__DIR__) . '/routes.php')($router, new \Voltix\Services($connection, $session));
    $app = new Application(static fn () => null, $router);
    $documents = new \Voltix\Commerce\Documents($connection);
    $reporting = new \Voltix\Commerce\Reporting($connection);
    // Headers are frozen independently of the model constants and controller implementation.
    $exports = [
        '/api/sales/export' => ['sales.csv', ['id', 'sale_code', 'state', 'sold_at', 'cashier_id', 'cashier_name', 'customer_name', 'note', 'discount_type', 'discount_value', 'subtotal', 'discount_amount', 'tax_rate', 'tax_amount', 'total', 'currency_symbol', 'payment_method', 'amount_tendered', 'change_due', 'items_count', 'units_sold', 'refunded_total', 'net_total', 'status'], static fn (array $actor, array $query) => $documents->saleExport($actor, $query)],
        '/api/reports/summary/export' => ['voltix-summary.csv', ['sales_count', 'gross_sales', 'refunds', 'net_sales', 'average_sale', 'units_sold'], static fn (array $actor, array $query) => $reporting->export($actor, 'summary', $query)],
        '/api/reports/sales-trend/export' => ['voltix-sales-trend.csv', ['period', 'sales_count', 'gross_sales', 'refunds', 'net_sales'], static fn (array $actor, array $query) => $reporting->export($actor, 'sales-trend', $query)],
        '/api/reports/products/export' => ['voltix-products.csv', ['product_id', 'product_name', 'sku', 'units_sold', 'gross_sales', 'refunds', 'net_sales'], static fn (array $actor, array $query) => $reporting->export($actor, 'products', $query)],
        '/api/reports/cashiers/export' => ['voltix-cashiers.csv', ['cashier_id', 'cashier_name', 'sales_count', 'gross_sales', 'refunds', 'net_sales'], static fn (array $actor, array $query) => $reporting->export($actor, 'cashiers', $query)],
        '/api/reports/inventory/export' => ['voltix-inventory.csv', ['product_id', 'sku', 'name', 'stock', 'cost', 'inventory_value'], static fn (array $actor, array $query) => $reporting->export($actor, 'inventory', $query)],
    ];
    $body = static function (JsonResponse $response, bool $head = false): string {
        ob_start();
        $response->send($head);
        return ob_get_clean();
    };
    $csvRows = static function (string $csv): array {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $csv);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, escape: '')) !== false) { $rows[] = $row; }
        fclose($stream);
        return $rows;
    };
    foreach ($exports as $path => [$filename, $columns, $read]) {
        $connection->rows = [];
        expect($read($actor, []) === ['columns' => $columns, 'rows' => []],
            $path . ' model returns ordered data, including headers for empty results');
        $response = $app->handle('GET', $path);
        expect($response instanceof CsvResponse && $response->status === 200
            && $response->headers['Content-Disposition'] === 'attachment; filename="' . $filename . '"',
            $path . ' controller owns the CSV response and filename');
        expect($body($response) === '"' . implode('","', $columns) . "\"\r\n",
            $path . ' empty export preserves exact CSV bytes');
        $head = $app->handle('HEAD', $path);
        expect($head instanceof CsvResponse && $body($head, true) === '',
            $path . ' controller response supports bodyless HEAD');
        $before = count($connection->queries);
        apiError(static fn () => $read($staff, []), 403, 'FORBIDDEN');
        apiError(static fn () => $read($actor, ['page' => '1']), 422, 'VALIDATION_ERROR');
        expect(count($connection->queries) === $before, $path . ' model rejects role/filter violations before queries');
        $connection->rows = array_fill(0, 10001, []);
        apiError(static fn () => $read($actor, []), 422, 'EXPORT_LIMIT');
    }
    $connection->rows = [];
    $before = count($connection->queries);
    apiError(static fn () => $reporting->export($actor, 'unknown', []), 404, 'NOT_FOUND');
    expect(count($connection->queries) === $before, 'unknown report export fails before querying');

    $sale = array_fill_keys($exports['/api/sales/export'][1], '');
    $sale = array_replace($sale, ['id' => '9223372036854775807', 'sold_at' => '2026-01-01T00:00:00.000000+00:00',
        'customer_name' => '=SUM(1,2) "customer"',
        'total' => '999999999999.99', 'refunded_total' => '0', 'items_count' => '2', 'units_sold' => '2']);
    $connection->rows = [$sale];
    $data = $documents->saleExport($actor, []);
    expect($data['rows'][0] === array_replace($sale, ['refunded_total' => '0.00', 'items_count' => 2, 'units_sold' => 2]),
        'sales model preserves exact money/IDs and leaves CSV escaping to presentation');
    $csv = $csvRows($body($app->handle('GET', '/api/sales/export')));
    $record = array_combine($csv[0], $csv[1]);
    expect($record['id'] === '9223372036854775807' && $record['total'] === '999999999999.99'
        && $record['customer_name'] === "'=SUM(1,2) \"customer\"" && $record['refunded_total'] === '0.00',
        'sales controller preserves column alignment, exact money and spreadsheet formula protection');

    $inventory = ['product_id' => '9223372036854775807', 'sku' => '=SUM(1,2)', 'name' => "quote, \"item\"\nnext line",
        'stock' => '-2', 'cost' => '0.50', 'inventory_value' => '-1.00'];
    $connection->rows = [$inventory];
    expect($reporting->export($actor, 'inventory', [])['rows'] === [array_replace($inventory, ['stock' => -2])],
        'report model returns typed counts and unescaped data');
    $csv = $csvRows($body($app->handle('GET', '/api/reports/inventory/export')));
    expect($csv[1] === ['9223372036854775807', "'=SUM(1,2)", "quote, \"item\"\nnext line", '-2', '0.50', '-1.00'],
        'report controller preserves multiline text, formula protection and signed numeric values');
}

$checks = 0;
function expect(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $checks++;
}
function apiError(Closure $action, int $status, string $code): void
{
    try {
        $action();
    } catch (ApiException $error) {
        expect($error->status === $status && $error->errorCode === $code, $code . ' response');
        return;
    }
    throw new RuntimeException('FAIL: Expected ' . $code);
}

try {
    testApiRouteContracts();
    testExportPresentationBoundary();
    expect(ModuleSupport::publicRow(['product_id' => 123, 'quantity_change' => -1], true,
        ['product_id', 'quantity_change']) === ['product_id' => '123', 'quantity_change' => -1],
        'movement foreign key is a string while quantities remain integers');
    expect(ModuleSupport::publicRow(['product_id' => PHP_INT_MAX], true, ['product_id'])['product_id'] === '9223372036854775807',
        'PostgreSQL bigint maximum remains exact before JSON serialization');
    expect(ModuleSupport::publicRow(['product_id' => null], true, ['product_id'])['product_id'] === null,
        'optional foreign key null is preserved');
    $identity = null;
    $csrfChecks = 0;
    $authChecks = 0;
    $router = new Router(static function () use (&$identity, &$authChecks): ?array { $authChecks++; return $identity; },
        static function (Request $request) use (&$csrfChecks): void {
            $csrfChecks++;
            if ($request->header('X-CSRF-Token') !== 'offline-token') {
                throw new ApiException(403, 'CSRF_FAILED', 'Invalid CSRF token.');
            }
        });
    $router->add('GET', '/api/users/{id}', static fn (Context $context) => JsonResponse::success(['id' => $context->params['id']]),
        ['users:write'], roles: ['admin']);
    $router->add('POST', '/api/users/{id}', static fn (Context $context) => JsonResponse::success($context->request->json()),
        ['users:write'], roles: ['admin']);
    $app = new Application(static fn () => null, $router);
    $router->add('GET', '/api/example/export', static fn () => JsonResponse::success(['export' => true]), public: true);
    $router->add('GET', '/api/example/{id}', static fn () => JsonResponse::success(['export' => false]), public: true);
    $router->add('POST', '/api/example/{id}', static fn () => JsonResponse::success([]), public: true);
    expect($app->handle('GET', '/api/example/export')->payload['data']['export'], 'literal route wins independently of registration order');
    expect($app->handle('POST', '/api/example/export')->status === 405, 'literal path reserves its allowed methods');
    expect($app->handle('GET', '/missing')->status === 404 && $authChecks === 0, 'unknown routes skip authentication');
    $response = $app->handle('PUT', '/api/users/7');
    expect($response->status === 405 && $response->headers['Allow'] === 'GET, HEAD, POST' && $authChecks === 0,
        '405 advertises allowed methods without session or database work');
    expect($app->handle('GET', '/api/users/7')->status === 401, 'unauthenticated reads rejected');
    expect($app->handle('POST', '/api/users/7')->status === 401 && $csrfChecks === 0, 'authenticate before CSRF');
    $identity = ['id' => '2', 'role_code' => 'staff', 'status' => 'active', 'permissions' => ['product:read']];
    expect($app->handle('POST', '/api/users/7', ['X-Role' => 'admin'], '{')->status === 403,
        'staff cannot override role using headers or reach JSON parsing');
    $identity['permissions'][] = 'users:write';
    expect($app->handle('GET', '/api/users/7')->status === 403, 'employee routes still require Admin role');
    $identity['role_code'] = 'admin';
    expect($app->handle('GET', '/api/users/7?role=staff')->payload['data']['id'] === '7', 'route parameters ignore query identity');
    expect($app->handle('HEAD', '/api/users/7')->status === 200, 'HEAD uses protected GET handler');
    expect($app->handle('POST', '/api/users/7')->payload['error']['code'] === 'CSRF_FAILED', 'write requires CSRF');
    $headers = ['Content-Type' => 'application/json; charset=utf-8', 'X-CSRF-Token' => 'offline-token'];
    expect($app->handle('POST', '/api/users/7', $headers, '{"name":"Test"}')->status === 200, 'authorized JSON write');
    expect($app->handle('POST', '/api/users/7', $headers, '{')->status === 400, 'malformed JSON rejected');
    foreach (['[]', 'null', '1', '"text"'] as $body) {
        expect($app->handle('POST', '/api/users/7', $headers, $body)->status === 400, 'JSON object required');
    }
    expect($app->handle('POST', '/api/users/7', ['X-CSRF-Token' => 'offline-token'], '{}')->status === 415, 'JSON content type required');
    expect($app->handle('POST', '/api/users/7', $headers, str_repeat(' ', 1048577))->status === 413, 'body size bounded');
    expect($app->handle('GET', '//other.example/api/health')->status === 400, 'absolute authority rejected');
    expect($app->handle('GET', '/api/users/7/')->status === 404, 'trailing slash not silently redirected');
    apiError(static fn () => (new Request('DELETE', '/api/users/7', body: '{}'))->requireEmptyBody(), 400, 'UNEXPECTED_BODY');
    foreach (['0', '-1', '1.1', '9223372036854775808', "1' OR 1=1", ['1']] as $id) {
        apiError(static fn () => Validator::id($id), 422, 'VALIDATION_ERROR');
    }
    expect(Validator::id('9223372036854775807') === '9223372036854775807', 'full bigint retained as string');
    expect(Validator::text('  Employee  ', 'name', 120) === 'Employee', 'text normalized');
    expect(Validator::email('Admin@Voltix.test') === 'admin@voltix.test', 'email case normalized');
    expect(Validator::integer('-2', 'quantity_change', -1000000, 1000000) === -2, 'signed stock quantities supported');
    expect(Validator::decimal('123.4', 'price') === '123.40', 'decimal normalized without floating point');
    expect(Validator::decimal('1000000000000.00', 'price') === '1000000000000.00', 'decimal upper bound retained exactly');
    foreach (['1000000000000.01', '1e2', 'NaN', '1.001', 1.2, '-1.00'] as $amount) {
        apiError(static fn () => Validator::decimal($amount, 'price'), 422, 'VALIDATION_ERROR');
    }
    expect(Validator::date('2028-02-29', 'date') === '2028-02-29', 'valid leap day accepted');
    apiError(static fn () => Validator::date('2026-02-29', 'date'), 422, 'VALIDATION_ERROR');
    expect(Validator::boolean(false, 'enabled') === false, 'JSON false preserved');
    apiError(static fn () => Validator::boolean('false', 'enabled'), 422, 'VALIDATION_ERROR');
    apiError(static fn () => Validator::items([], 'items'), 422, 'VALIDATION_ERROR');
    $nested = (new Request('POST', '/api/example', ['Content-Type' => 'application/json'], '{"items":[{"quantity":2}]}'))->json();
    expect($nested['items'][0]['quantity'] === 2, 'nested JSON decoded to reusable associative arrays');
    apiError(static fn () => Validator::only(['role' => 'admin'], ['name']), 422, 'VALIDATION_ERROR');
    apiError(static fn () => Validator::text("bad\0value", 'name', 120), 422, 'VALIDATION_ERROR');
    apiError(static fn () => Validator::integer(['page'], 'page', 1, 100), 422, 'VALIDATION_ERROR');
    foreach (['23505' => 409, '23514' => 409, '42501' => 403, '08006' => 503, 'XX000' => 500] as $state => $status) {
        $error = new PDOException('sensitive SQL and bindings', (int) $state);
        // PDO codes may contain alphabetic SQLSTATEs.
        $error->errorInfo = [$state];
        $property = new ReflectionProperty(Exception::class, 'code');
        $property->setValue($error, $state);
        $translated = Errors::translate($error);
        expect($translated->status === $status && !str_contains(json_encode($translated->response()->payload), 'sensitive'),
            'database errors mapped without native details');
    }
    $password = bin2hex(random_bytes(16)) . ' ';
    $hash = Passwords::hash($password);
    expect(password_verify($password, $hash) && !password_verify(trim($password), $hash), 'password whitespace preserved');
    expect(!Passwords::needsRehash($hash), 'current password policy accepted');
    foreach (['short', str_repeat('x', 73), "twelve-characters\0", ['password']] as $invalid) {
        apiError(static fn () => Passwords::validate($invalid), 422, 'VALIDATION_ERROR');
    }
    $fields = EmployeeInput::fields(['employee_code' => 'EMP-T', 'name' => 'Offline', 'email' => 'offline@voltix.test',
        'role_code' => 'staff', 'password' => $password], true);
    expect(password_verify($password, $fields['password_hash']) && !isset($fields['password']) && $fields['status'] === 'active',
        'employee creation hashes password and applies schema defaults');
    foreach (['id', 'password_hash', 'permissions', 'last_active_at', 'created_at'] as $field) {
        apiError(static fn () => EmployeeInput::fields([$field => 'injected'], false), 422, 'VALIDATION_ERROR');
    }
    apiError(static fn () => EmployeeInput::fields([], false), 422, 'VALIDATION_ERROR');
    apiError(static fn () => EmployeeInput::fields(['role_code' => 'superadmin'], false), 422, 'VALIDATION_ERROR');
    apiError(static fn () => EmployeeInput::fields(['status' => 'inactive'], false), 422, 'VALIDATION_ERROR');
    apiError(static fn () => EmployeeInput::filters(['page' => '0']), 422, 'VALIDATION_ERROR');
    expect(EmployeeInput::filters([]) === ['page' => 1, 'per_page' => 25], 'pagination bounded defaults');

    $csv = CsvResponse::fromRows(['text', 'quantity', 'price', 'optional'], [
        [" \u{00A0}\u{FEFF}=SUM(1,2)", -7, '-14.00', null],
        ["quote, \"text\"\nnext line", 0, '1.00', ''],
        ["\t+SUM(1,2)", 1, '2.00', '-1+2'],
        ['@SUM(1,2)', 2, '3.00', ' -SUM(1,2)'],
    ], "../exports\r\nUnsafe.csv");
    ob_start();
    $csv->send();
    $csvBody = ob_get_clean();
    $csvStream = fopen('php://memory', 'r+');
    fwrite($csvStream, $csvBody);
    rewind($csvStream);
    fgetcsv($csvStream, escape: '');
    expect(fgetcsv($csvStream, escape: '') === ["' \u{00A0}\u{FEFF}=SUM(1,2)", '-7', '-14.00', ''],
        'shared CSV neutralizes whitespace-prefixed formulas and preserves signed numeric values');
    expect(fgetcsv($csvStream, escape: '') === ["quote, \"text\"\nnext line", '0', '1.00', ''],
        'shared CSV preserves quotes, commas, newlines and empty cells');
    expect(fgetcsv($csvStream, escape: '') === ["'\t+SUM(1,2)", '1', '2.00', "'-1+2"]
        && fgetcsv($csvStream, escape: '') === ["'@SUM(1,2)", '2', '3.00', "' -SUM(1,2)"],
        'shared CSV protects all formula prefixes across inventory and commerce exports');
    fclose($csvStream);
    expect($csv->headers['Content-Disposition'] === 'attachment; filename="exports-Unsafe.csv"', 'shared CSV sanitizes download filenames');
    ob_start();
    $csv->send(true);
    expect(ob_get_clean() === '', 'shared CSV emits no body for HEAD');

    $sessionEnvironment = [];
    foreach (['APP_ENV', 'SESSION_COOKIE_SECURE', 'SESSION_IDLE_SECONDS', 'SESSION_ABSOLUTE_SECONDS'] as $key) {
        $sessionEnvironment[$key] = getenv($key);
        putenv($key);
    }
    $previousAddress = $_SERVER['REMOTE_ADDR'] ?? null;
    try {
        expect(SessionConfig::fromEnvironment()->secure, 'Secure cookies are the configuration default');
        putenv('SESSION_COOKIE_SECURE=false');
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        try { SessionConfig::fromEnvironment(); expect(false, 'production cookie downgrade rejected'); }
        catch (RuntimeException $error) { if (str_starts_with($error->getMessage(), 'FAIL:')) { throw $error; } expect(true, 'production cookie downgrade rejected'); }
        putenv('APP_ENV=development');
        $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
        try { SessionConfig::fromEnvironment(); expect(false, 'nonloopback cookie downgrade rejected'); }
        catch (RuntimeException $error) { if (str_starts_with($error->getMessage(), 'FAIL:')) { throw $error; } expect(true, 'nonloopback cookie downgrade rejected'); }
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        expect(!SessionConfig::fromEnvironment()->secure, 'explicit loopback HTTP development allowed');
    } finally {
        foreach ($sessionEnvironment as $key => $value) { $value === false ? putenv($key) : putenv($key . '=' . $value); }
        if ($previousAddress === null) { unset($_SERVER['REMOTE_ADDR']); } else { $_SERVER['REMOTE_ADDR'] = $previousAddress; }
    }

    $sessionDirectory = sys_get_temp_dir() . '/voltix-session-tests-' . bin2hex(random_bytes(8));
    mkdir($sessionDirectory, 0700);
    $originalSavePath = session_save_path();
    session_save_path($sessionDirectory);
    $now = 100000;
    $session = new NativeSession(new SessionConfig(true, 60, 120), static function () use (&$now): int { return $now; });
    try {
        expect($session->identity() === null, 'anonymous session has no identity');
        $token = $session->csrfToken();
        expect(strlen($token) === 64 && $session->csrfToken() === $token, 'CSRF token stable within session');
        apiError(static fn () => $session->verifyCsrf(str_repeat('0', 64)), 403, 'CSRF_FAILED');
        $session->verifyCsrf($token);
        $options = session_get_cookie_params();
        expect($options['secure'] && $options['httponly'] && $options['samesite'] === 'Strict' && $options['path'] === '/api'
            && ini_get('session.use_strict_mode') === '1' && ini_get('session.use_only_cookies') === '1', 'secure session settings');
        $user = ['id' => '1', 'role_code' => 'admin', 'status' => 'active', 'password_hash' => $hash, 'updated_at' => 'test-version'];
        $oldId = session_id();
        $session->establish($user);
        expect(session_id() !== $oldId && $session->csrfToken() !== $token, 'login rotates identifier and CSRF');
        expect($session->identity()['user_id'] === '1' && !isset($_SESSION['role_code'], $_SESSION['password_hash']), 'session retains minimal identity');
        apiError(static fn () => $session->verifyCsrf($token), 403, 'CSRF_FAILED');
        $now += 61;
        expect($session->identity() === null, 'idle expiry removes authentication');
        $session->establish($user);
        for ($i = 0; $i < 3; $i++) { $now += 40; $session->csrfToken(); }
        expect($session->identity() === null, 'absolute expiry despite ongoing activity');
        $session->establish($user);
        $session->destroy();
        expect(session_status() !== PHP_SESSION_ACTIVE && session_id() === '', 'logout destroys session and identifier');
        expect($session->identity() === null, 'logout leaves no authenticated session');
    } finally {
        if (session_status() === PHP_SESSION_ACTIVE) { $session->destroy(); }
        session_save_path($originalSavePath);
        foreach (glob($sessionDirectory . '/sess_*') ?: [] as $file) { unlink($file); }
        rmdir($sessionDirectory);
    }
    echo $checks . " shared-foundation offline checks passed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof RuntimeException && str_starts_with($error->getMessage(), 'FAIL:')
        ? $error->getMessage() . "\n" : "Foundation tests could not complete; no exception details printed.\n");
    exit(1);
}
