<?php

declare(strict_types=1);

namespace Voltix\Commerce;

use Voltix\Auth\Authorization;
use Voltix\Http\Context;
use Voltix\Http\JsonResponse;
use Voltix\Http\Router;
use Voltix\Services;
use Voltix\Validation\Validator;

final class Routes
{
    public static function register(Router $router, Services $services): void
    {
        $documents = static fn () => new Documents($services->connection());
        $reports = static fn () => new Reporting($services->connection());

        $router->add('POST', '/api/sales', static function (Context $c) use ($services, $documents): JsonResponse {
            Validator::only($c->request->query, []);
            $data = (new Posting($services->connection()))->checkout($c->user, $c->request->json('items'),
                static fn (string $id) => $documents()->createdSale($c->user, $id));
            return JsonResponse::success($data, 201, ['Location' => '/api/sales/' . $data['sale']['id']]);
        }, ['pos:sell']);
        $router->add('GET', '/api/sales', static fn (Context $c) =>
            JsonResponse::success($documents()->sales($c->user, $c->request->query)));
        $router->add('GET', '/api/sales/export', static fn (Context $c) =>
            $documents()->saleExport($c->user, $c->request->query), ['sales:export'], roles: ['admin']);

        $router->add('POST', '/api/returns', static function (Context $c) use ($services, $documents): JsonResponse {
            Authorization::requireAccess($c->user, [$c->user['role_code'] === 'admin' ? 'returns:process:all' : 'returns:process:own']);
            Validator::only($c->request->query, []);
            $version = $c->request->hasHeader('X-Sale-Version') ? $c->request->header('X-Sale-Version') : null;
            $data = (new Posting($services->connection()))->refund($c->user, $c->request->json('items'),
                static fn (string $id) => $documents()->createdRefund($c->user, $id), $version);
            return JsonResponse::success($data, 201, ['Location' => '/api/returns/' . $data['return']['id']]);
        });
        $router->add('GET', '/api/returns', static fn (Context $c) =>
            JsonResponse::success($documents()->returns($c->user, $c->request->query)));

        foreach (['sales' => 'sale', 'returns' => 'refund'] as $resource => $read) {
            foreach (['', '/receipt'] as $suffix) {
                $router->add('GET', "/api/$resource/{id}$suffix", static function (Context $c) use ($documents, $read, $suffix): JsonResponse {
                    Validator::only($c->request->query, []);
                    $data = $documents()->$read($c->user, $c->params['id'], $suffix === '/receipt');
                    $headers = isset($data['sale'])
                        ? ['X-Sale-Version' => (string) array_sum(array_column($data['sale']['items'], 'returned_quantity'))] : [];
                    return JsonResponse::success($data, headers: $headers);
                });
            }
        }

        $router->add('GET', '/api/dashboard', static fn (Context $c) =>
            JsonResponse::success($reports()->dashboard($c->user, $c->request->query)), ['dashboard:read']);
        foreach (['summary', 'sales-trend', 'products', 'cashiers', 'inventory'] as $type) {
            $router->add('GET', '/api/reports/' . $type, static fn (Context $c) =>
                JsonResponse::success($reports()->report($c->user, $type, $c->request->query)), ['reports:read'], roles: ['admin']);
        }
        $router->add('GET', '/api/reports/{type}/export', static fn (Context $c) =>
            $reports()->export($c->user, $c->params['type'], $c->request->query), ['reports:read'], roles: ['admin']);
    }
}
