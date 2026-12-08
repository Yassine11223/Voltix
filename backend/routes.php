<?php

declare(strict_types=1);

use Voltix\Http\Context;
use Voltix\Http\CsvResponse;
use Voltix\Http\JsonResponse;
use Voltix\Http\Router;
use Voltix\Services;
use Voltix\Users\EmployeeInput;

/** Business-module owners register routes here using the same services and middleware. */
return static function (Router $router, Services $services): void {
    \Voltix\Commerce\Routes::register($router, $services);
    $router->add('GET', '/api/health', static function (Context $context) use ($services): JsonResponse {
        $services->checkDatabase();
        return JsonResponse::success(['status' => 'ok']);
    }, public: true);
    $router->add('GET', '/api/auth/csrf', static fn (Context $context) => JsonResponse::success(['csrf_token' => $services->session()->csrfToken()]), public: true);
    $router->add('POST', '/api/auth/login', static function (Context $context) use ($services): JsonResponse {
        $input = $context->request->json();
        return JsonResponse::success($services->auth()->login($input));
    }, public: true);
    $router->add('GET', '/api/auth/me', static fn (Context $context) => JsonResponse::success([
        'user' => EmployeeInput::publicUser($context->user), 'permissions' => $context->user['permissions'], 'csrf_token' => $services->session()->csrfToken(),
    ]));
    $router->add('POST', '/api/auth/logout', static function (Context $context) use ($services): JsonResponse {
        $context->request->requireEmptyBody();
        $services->session()->destroy();
        return JsonResponse::success(['logged_out' => true]);
    });
    $router->add('GET', '/api/users', static fn (Context $context) => JsonResponse::success($services->employees()->list($context->user, $context->request->query)),
        ['users:write'], roles: ['admin']);
    $router->add('GET', '/api/users/{id}', static fn (Context $context) => JsonResponse::success(['user' => $services->employees()->get($context->user, $context->params['id'])]),
        ['users:write'], roles: ['admin']);
    $router->add('POST', '/api/users', static function (Context $context) use ($services): JsonResponse {
        $user = $services->employees()->create($context->user, $context->request->json());
        return JsonResponse::success(['user' => $user], 201, ['Location' => '/api/users/' . $user['id']]);
    }, ['users:write'], roles: ['admin']);
    $router->add('PATCH', '/api/users/{id}', static fn (Context $context) => JsonResponse::success([
        'user' => $services->employees()->update($context->user, $context->params['id'], $context->request->json()),
    ]), ['users:write'], roles: ['admin']);
    $router->add('DELETE', '/api/users/{id}', static function (Context $context) use ($services): JsonResponse {
        $context->request->requireEmptyBody();
        $user = $services->employees()->update($context->user, $context->params['id'], ['status' => 'suspended']);
        return JsonResponse::success(['user' => $user]);
    }, ['users:write'], roles: ['admin']);

    $router->add('GET', '/api/products', static fn (Context $context) => JsonResponse::success(
        $services->products()->list($context->user, $context->request->query)), ['product:read']);
    $router->add('GET', '/api/products/export', static function (Context $context) use ($services): CsvResponse {
        $admin = $context->user['role_code'] === 'admin';
        $items = $services->products()->export($context->user, $context->request->query);
        $fields = ['id', 'product_code', 'sku', 'name', 'category_id', 'category_name', 'supplier_id', 'price',
            'low_stock_threshold', 'description', 'status', 'stock', 'stock_status', 'created_at', 'updated_at'];
        if ($admin) {
            $fields = array_merge($fields, ['cost', 'supplier_code', 'supplier_name', 'supplier_contact_person', 'supplier_phone',
                'supplier_email', 'supplier_address', 'supplier_status']);
        }
        return CsvResponse::fromRows($fields, array_map(static fn (array $item): array => array_map(
            static fn (string $field): mixed => $item[$field] ?? '', $fields), $items), 'voltix-products.csv');
    }, ['product:read']);
    $router->add('GET', '/api/products/{id}', static fn (Context $context) => JsonResponse::success([
        'product' => $services->products()->get($context->user, $context->params['id']),
    ]), ['product:read']);
    $router->add('POST', '/api/products', static function (Context $context) use ($services): JsonResponse {
        $product = $services->products()->create($context->user, $context->request->json());
        return JsonResponse::success(['product' => $product], 201, ['Location' => '/api/products/' . $product['id']]);
    }, ['product:write']);
    $router->add('PATCH', '/api/products/{id}', static fn (Context $context) => JsonResponse::success([
        'product' => $services->products()->update($context->user, $context->params['id'], $context->request->json()),
    ]), ['product:write']);
    $router->add('DELETE', '/api/products/{id}', static function (Context $context) use ($services): JsonResponse {
        $context->request->requireEmptyBody();
        return JsonResponse::success($services->products()->delete($context->user, $context->params['id']));
    }, ['product:delete']);

    $router->add('GET', '/api/categories', static fn (Context $context) => JsonResponse::success(
        $services->products()->categories($context->user, $context->request->query)), ['product:read']);
    $router->add('POST', '/api/categories', static function (Context $context) use ($services): JsonResponse {
        $category = $services->products()->createCategory($context->user, $context->request->json());
        return JsonResponse::success(['category' => $category], 201, ['Location' => '/api/categories/' . $category['id']]);
    }, ['product:write']);
    $router->add('PATCH', '/api/categories/{id}', static fn (Context $context) => JsonResponse::success([
        'category' => $services->products()->updateCategory($context->user, $context->params['id'], $context->request->json()),
    ]), ['product:write']);
    $router->add('DELETE', '/api/categories/{id}', static function (Context $context) use ($services): JsonResponse {
        $context->request->requireEmptyBody();
        return JsonResponse::success($services->products()->deleteCategory($context->user, $context->params['id']));
    }, ['product:write']);

    $router->add('GET', '/api/inventory', static fn (Context $context) => JsonResponse::success(
        $services->inventory()->list($context->user, $context->request->query)), ['inventory:read']);
    $router->add('GET', '/api/inventory/export', static function (Context $context) use ($services): CsvResponse {
        $admin = $context->user['role_code'] === 'admin';
        $items = $services->inventory()->export($context->user, $context->request->query);
        $fields = ['id', 'product_code', 'sku', 'name', 'category_id', 'category_name', 'supplier_id', 'price',
            'low_stock_threshold', 'description', 'status', 'stock', 'stock_status', 'created_at', 'updated_at'];
        if ($admin) {
            $fields = array_merge($fields, ['cost', 'supplier_code', 'supplier_name', 'supplier_contact_person', 'supplier_phone',
                'supplier_email', 'supplier_address', 'supplier_status']);
        }
        return CsvResponse::fromRows($fields, array_map(static fn (array $item): array => array_map(
            static fn (string $field): mixed => $item[$field] ?? '', $fields), $items), 'voltix-inventory.csv');
    }, ['inventory:read']);
    $router->add('GET', '/api/inventory/summary', static fn (Context $context) => JsonResponse::success(
        $services->inventory()->summary($context->user, $context->request->query)), ['inventory:read']);
    $router->add('GET', '/api/stock-movements', static fn (Context $context) => JsonResponse::success(
        $services->inventory()->movements($context->user, $context->request->query)), ['movement:read']);
    $router->add('GET', '/api/stock-movements/export', static function (Context $context) use ($services): CsvResponse {
        $fields = ['id', 'product_id', 'movement_type', 'quantity_change', 'stock_before', 'stock_after', 'reason', 'reference',
            'actor_id', 'actor_name', 'product_name', 'sku', 'occurred_at', 'recorded_at', 'sale_item_id', 'receipt_item_id', 'return_item_id'];
        $items = $services->inventory()->movementExport($context->user, $context->request->query);
        return CsvResponse::fromRows($fields, array_map(static fn (array $item): array => array_map(
            static fn (string $field): mixed => $item[$field] ?? '', $fields), $items), 'voltix-stock-movements.csv');
    }, ['movement:read']);
    $router->add('POST', '/api/inventory/initial', static fn (Context $context) => JsonResponse::success(
        $services->inventory()->initial($context->user, $context->request->json()), 201), ['inventory:write']);
    $router->add('POST', '/api/inventory/adjustments', static fn (Context $context) => JsonResponse::success(
        $services->inventory()->adjust($context->user, $context->request->json()), 201), ['inventory:write']);
    $router->add('GET', '/api/stock-receipts', static fn (Context $context) => JsonResponse::success(
        $services->inventory()->receipts($context->user, $context->request->query)), ['inventory:write']);
    $router->add('GET', '/api/stock-receipts/{id}', static fn (Context $context) => JsonResponse::success([
        'receipt' => $services->inventory()->receipt($context->user, $context->params['id']),
    ]), ['inventory:write']);
    $router->add('POST', '/api/stock-receipts', static function (Context $context) use ($services): JsonResponse {
        $receipt = $services->inventory()->receive($context->user, $context->request->json());
        return JsonResponse::success(['receipt' => $receipt], 201, ['Location' => '/api/stock-receipts/' . $receipt['id']]);
    }, ['inventory:write']);

    $router->add('GET', '/api/suppliers', static fn (Context $context) => JsonResponse::success(
        $services->suppliers()->list($context->user, $context->request->query)), ['supplier:read']);
    $router->add('GET', '/api/suppliers/{id}', static fn (Context $context) => JsonResponse::success([
        'supplier' => $services->suppliers()->get($context->user, $context->params['id']),
    ]), ['supplier:read']);
    $router->add('POST', '/api/suppliers', static function (Context $context) use ($services): JsonResponse {
        $supplier = $services->suppliers()->create($context->user, $context->request->json());
        return JsonResponse::success(['supplier' => $supplier], 201, ['Location' => '/api/suppliers/' . $supplier['id']]);
    }, ['supplier:write']);
    $router->add('PATCH', '/api/suppliers/{id}', static fn (Context $context) => JsonResponse::success([
        'supplier' => $services->suppliers()->update($context->user, $context->params['id'], $context->request->json()),
    ]), ['supplier:write']);
    $router->add('DELETE', '/api/suppliers/{id}', static function (Context $context) use ($services): JsonResponse {
        $context->request->requireEmptyBody();
        return JsonResponse::success($services->suppliers()->delete($context->user, $context->params['id']));
    }, ['supplier:delete']);
    $router->add('POST', '/api/supplier-requests', static function (Context $context) use ($services): JsonResponse {
        return JsonResponse::success($services->suppliers()->submitPublic($context->request->json()), 201);
    }, public: true, csrf: false);
    $router->add('GET', '/api/supplier-requests', static fn (Context $context) => JsonResponse::success(
        $services->suppliers()->requests($context->user, $context->request->query)), ['supplier:write']);
    $router->add('GET', '/api/supplier-requests/{id}', static fn (Context $context) => JsonResponse::success([
        'request' => $services->suppliers()->request($context->user, $context->params['id']),
    ]), ['supplier:write']);
    $router->add('POST', '/api/supplier-requests/{id}/review', static fn (Context $context) => JsonResponse::success(
        $services->suppliers()->review($context->user, $context->params['id'], $context->request->json())), ['supplier:write']);

    $router->add('GET', '/api/settings', static fn (Context $context) => JsonResponse::success([
        'settings' => $services->settings()->get($context->user),
    ]), ['pos:sell']);
    $router->add('PATCH', '/api/settings', static fn (Context $context) => JsonResponse::success([
        'settings' => $services->settings()->update($context->user, $context->request->json()),
    ]), ['settings:write']);
};
