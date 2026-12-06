<?php

declare(strict_types=1);

namespace Voltix;

use Closure;
use RuntimeException;
use Voltix\Http\JsonResponse;

final class Application
{
    /** The callback performs the real SELECT 1 in production and is replaceable in offline tests. */
    public function __construct(private readonly Closure $checkDatabase)
    {
    }

    public function handle(string $method, string $requestTarget): JsonResponse
    {
        $path = parse_url($requestTarget, PHP_URL_PATH);
        if ($path !== '/api/health') {
            return JsonResponse::error('NOT_FOUND', 'Endpoint not found.', 404);
        }

        if ($method !== 'GET' && $method !== 'HEAD') {
            return JsonResponse::error('METHOD_NOT_ALLOWED', 'Method not allowed.', 405, ['Allow' => 'GET, HEAD']);
        }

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
