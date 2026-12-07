<?php

declare(strict_types=1);

namespace Voltix;

use Closure;
use RuntimeException;
use PDOException;
use Voltix\Database\ConnectionFailure;
use Voltix\Database\Errors;
use Voltix\Http\ApiException;
use Voltix\Http\Context;
use Voltix\Http\JsonResponse;
use Voltix\Http\Request;
use Voltix\Http\Router;

require_once dirname(__DIR__) . '/autoload.php';

final class Application
{
    private readonly Router $router;

    /** Supplied routers own their registration; retain the original standalone health-only API. */
    public function __construct(private readonly Closure $checkDatabase, ?Router $router = null)
    {
        $this->router = $router ?? new Router(static fn () => null, static fn () => null);
        if ($router === null) {
            $this->router->add('GET', '/api/health', fn (Context $context): JsonResponse => $this->health(), public: true);
        }
    }

    public function handle(string $method, string $requestTarget, array $headers = [], string $body = ''): JsonResponse
    {
        try {
            return $this->dispatch(new Request($method, $requestTarget, $headers, $body));
        } catch (ApiException $error) {
            return $error->response();
        }
    }

    public function dispatch(Request $request): JsonResponse
    {
        try {
            return $this->router->dispatch($request);
        } catch (ApiException $error) {
            return $error->response();
        } catch (ConnectionFailure) {
            return ApiException::unavailable()->response();
        } catch (PDOException $error) {
            return Errors::translate($error)->response();
        }
    }

    private function health(): JsonResponse
    {
        try {
            ($this->checkDatabase)();
        } catch (RuntimeException) {
            // Fixed text only: never log exception messages, traces, DSNs or environment values.
            error_log('Voltix API: database health check unavailable. Check local configuration, PDO_PGSQL and TLS.');

            return JsonResponse::error('SERVICE_UNAVAILABLE', 'Service is temporarily unavailable.', 503);
        }

        return JsonResponse::success(['status' => 'ok']);
    }
}
