<?php

declare(strict_types=1);

use Voltix\Http\Context;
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
};
