<?php

declare(strict_types=1);

use Voltix\Http\Router;
use Voltix\Services;

/** Business-module owners register routes here using the same services and middleware. */
return static function (Router $router, Services $services): void {
    $products = new \Voltix\Controllers\ProductController($services);
    $health = new \Voltix\Controllers\HealthController($services);
    $auth = new \Voltix\Controllers\AuthController($services);
    $users = new \Voltix\Controllers\UserController($services);
    $settings = new \Voltix\Controllers\SettingsController($services);
    $inventory = new \Voltix\Controllers\InventoryController($services);
    $supplier = new \Voltix\Controllers\SupplierController($services);
    \Voltix\Commerce\Routes::register($router, $services);
    $router->add('GET', '/api/health', $health->index(...), public: true);
    $router->add('GET', '/api/auth/csrf', $auth->csrf(...), public: true);
    $router->add('POST', '/api/auth/login', $auth->login(...), public: true);
    $router->add('GET', '/api/auth/me', $auth->me(...));
    $router->add('POST', '/api/auth/logout', $auth->logout(...));
    $router->add('GET', '/api/users', $users->index(...),
        ['users:write'], roles: ['admin']);
    $router->add('GET', '/api/users/{id}', $users->show(...),
        ['users:write'], roles: ['admin']);
    $router->add('POST', '/api/users', $users->create(...), ['users:write'], roles: ['admin']);
    $router->add('PATCH', '/api/users/{id}', $users->update(...), ['users:write'], roles: ['admin']);
    $router->add('DELETE', '/api/users/{id}', $users->delete(...), ['users:write'], roles: ['admin']);

    $router->add('GET', '/api/products', $products->index(...), ['product:read']);
    $router->add('GET', '/api/products/export', $products->export(...), ['product:read']);
    $router->add('GET', '/api/products/{id}', $products->show(...), ['product:read']);
    $router->add('POST', '/api/products', $products->create(...), ['product:write']);
    $router->add('PATCH', '/api/products/{id}', $products->update(...), ['product:write']);
    $router->add('DELETE', '/api/products/{id}', $products->delete(...), ['product:delete']);

    $router->add('GET', '/api/categories', $products->categories(...), ['product:read']);
    $router->add('POST', '/api/categories', $products->createCategory(...), ['product:write']);
    $router->add('PATCH', '/api/categories/{id}', $products->updateCategory(...), ['product:write']);
    $router->add('DELETE', '/api/categories/{id}', $products->deleteCategory(...), ['product:write']);

    $router->add('GET', '/api/inventory', $inventory->index(...), ['inventory:read']);
    $router->add('GET', '/api/inventory/export', $inventory->export(...), ['inventory:read']);
    $router->add('GET', '/api/inventory/summary', $inventory->summary(...), ['inventory:read']);
    $router->add('GET', '/api/stock-movements', $inventory->movements(...), ['movement:read']);
    $router->add('GET', '/api/stock-movements/export', $inventory->movementExport(...), ['movement:read']);
    $router->add('POST', '/api/inventory/initial', $inventory->initial(...), ['inventory:write']);
    $router->add('POST', '/api/inventory/adjustments', $inventory->adjust(...), ['inventory:write']);
    $router->add('GET', '/api/stock-receipts', $inventory->receipts(...), ['inventory:write']);
    $router->add('GET', '/api/stock-receipts/{id}', $inventory->receipt(...), ['inventory:write']);
    $router->add('POST', '/api/stock-receipts', $inventory->receive(...), ['inventory:write']);

    $router->add('GET', '/api/suppliers', $supplier->index(...), ['supplier:read']);
    $router->add('GET', '/api/suppliers/{id}', $supplier->show(...), ['supplier:read']);
    $router->add('POST', '/api/suppliers', $supplier->create(...), ['supplier:write']);
    $router->add('PATCH', '/api/suppliers/{id}', $supplier->update(...), ['supplier:write']);
    $router->add('DELETE', '/api/suppliers/{id}', $supplier->delete(...), ['supplier:delete']);
    $router->add('POST', '/api/supplier-requests', $supplier->submitPublic(...), public: true, csrf: false);
    $router->add('GET', '/api/supplier-requests', $supplier->requests(...), ['supplier:write']);
    $router->add('GET', '/api/supplier-requests/{id}', $supplier->request(...), ['supplier:write']);
    $router->add('POST', '/api/supplier-requests/{id}/review', $supplier->review(...), ['supplier:write']);

    $router->add('GET', '/api/settings', $settings->show(...), ['pos:sell']);
    $router->add('PATCH', '/api/settings', $settings->update(...), ['settings:write']);
};
