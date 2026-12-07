<?php

declare(strict_types=1);

namespace Voltix\Http;

use Closure;
use LogicException;
use Voltix\Auth\Authorization;

final class Router
{
    private array $routes = [];

    public function __construct(private readonly Closure $authenticate, private readonly Closure $checkCsrf)
    {
    }

    /** Secure defaults: authenticated routes; every unsafe method requires CSRF. GET also supports HEAD. */
    public function add(string $method, string $path, Closure $handler, array $permissions = [], bool $public = false,
        array $roles = [], bool $csrf = true): void
    {
        $method = strtoupper($method);
        foreach ($this->routes as $route) {
            if ($route['method'] === $method && $route['path'] === $path) {
                throw new LogicException('A route is already registered.');
            }
        }
        $pattern = preg_replace('/\\\{([A-Za-z][A-Za-z0-9_]*)\\\}/', '(?P<$1>[^/]+)', preg_quote($path, '~'));
        $this->routes[] = compact('method', 'path', 'pattern', 'handler', 'permissions', 'public', 'roles', 'csrf');
    }

    public function dispatch(Request $request): JsonResponse
    {
        $allowed = [];
        $selected = null;
        $params = [];
        $bestRank = PHP_INT_MAX;
        foreach ($this->routes as $route) {
            if (preg_match('~^' . $route['pattern'] . '$~D', $request->path, $matches) !== 1) {
                continue;
            }
            $rank = substr_count($route['path'], '{');
            if ($rank > $bestRank) {
                continue;
            }
            if ($rank < $bestRank) {
                // Literal routes such as /sales/export take precedence over /sales/{id}.
                $bestRank = $rank;
                $allowed = [];
                $selected = null;
                $params = [];
            }
            $allowed[] = $route['method'];
            if ($route['method'] === 'GET') {
                $allowed[] = 'HEAD';
            }
            if ($route['method'] === $request->method || ($request->method === 'HEAD' && $route['method'] === 'GET')) {
                $selected = $route;
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            }
        }
        if ($selected === null) {
            if ($allowed !== []) {
                throw new ApiException(405, 'METHOD_NOT_ALLOWED', 'Method not allowed.', headers: ['Allow' => implode(', ', array_unique($allowed))]);
            }
            throw new ApiException(404, 'NOT_FOUND', 'Endpoint not found.');
        }
        $user = $selected['public'] ? null : ($this->authenticate)();
        if (!$selected['public']) {
            if ($user === null) {
                throw ApiException::unauthorized();
            }
            Authorization::requireAccess($user, $selected['permissions'], $selected['roles']);
        }
        if ($request->isWrite() && $selected['csrf']) {
            ($this->checkCsrf)($request);
        }
        return ($selected['handler'])(new Context($request, $params, $user));
    }
}
