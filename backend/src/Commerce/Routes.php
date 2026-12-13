<?php

declare(strict_types=1);

namespace Voltix\Commerce;

use Voltix\Controllers\CommerceController;
use Voltix\Http\Router;
use Voltix\Services;

final class Routes
{
    public static function register(Router $router, Services $services): void
    {
        $controller = new CommerceController($services);

        $router->add('POST', '/api/sales', $controller->checkout(...), ['pos:sell']);
        $router->add('GET', '/api/sales', $controller->sales(...));
        $router->add('GET', '/api/sales/export', $controller->salesExport(...), ['sales:export'], roles: ['admin']);
        $router->add('POST', '/api/returns', $controller->createReturn(...));
        $router->add('GET', '/api/returns', $controller->returns(...));

        $router->add('GET', '/api/sales/{id}', $controller->sale(...));
        $router->add('GET', '/api/sales/{id}/receipt', $controller->saleReceipt(...));
        $router->add('GET', '/api/returns/{id}', $controller->refund(...));
        $router->add('GET', '/api/returns/{id}/receipt', $controller->refundReceipt(...));

        $router->add('GET', '/api/dashboard', $controller->dashboard(...), ['dashboard:read']);
        foreach (['summary' => 'summary', 'sales-trend' => 'salesTrend', 'products' => 'products',
            'cashiers' => 'cashiers', 'inventory' => 'inventory'] as $type => $action) {
            $router->add('GET', '/api/reports/' . $type, $controller->$action(...), ['reports:read'], roles: ['admin']);
        }
        $router->add('GET', '/api/reports/{type}/export', $controller->reportExport(...), ['reports:read'], roles: ['admin']);
    }
}
