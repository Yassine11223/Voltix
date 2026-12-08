<?php

declare(strict_types=1);

// Offline regression: use the real route registry and database probe with a PDO test double.
// Never read .env, connect to a database, or use real credentials here.
require_once dirname(__DIR__) . '/autoload.php';

use Voltix\Application;
use Voltix\Http\ApiException;
use Voltix\Http\JsonResponse;
use Voltix\Http\Request;
use Voltix\Http\Router;
use Voltix\Services;

final class HealthStatement extends PDOStatement
{
    public function __construct(private readonly mixed $result)
    {
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->result;
    }
}

final class HealthConnection extends PDO
{
    public array $queries = [];
    public bool $unavailable = false;
    public bool $noStatement = false;
    public mixed $result = '1';

    public function __construct()
    {
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        if ($this->unavailable) {
            throw new PDOException('private-driver-sentinel private-host-sentinel private-password-sentinel');
        }
        return $this->noStatement ? false : new HealthStatement($this->result);
    }
}

$checks = 0;
function healthCheck(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $checks++;
}

try {
    $connection = new HealthConnection();
    $services = new Services($connection);
    $authCalls = 0;
    $csrfCalls = 0;
    $router = new Router(static function () use (&$authCalls): ?array { $authCalls++; return null; },
        static function () use (&$csrfCalls): void { $csrfCalls++; throw new LogicException('Health must not require CSRF.'); });
    (require dirname(__DIR__) . '/routes.php')($router, $services);

    // Assert before constructing Application: constructor side effects must not hide a missing route.
    try {
        $response = $router->dispatch(new Request('GET', '/api/health'));
    } catch (ApiException $error) {
        $response = $error->response();
    }
    $success = ['success' => true, 'data' => ['status' => 'ok']];
    healthCheck($response->status === 200 && $response->payload === $success, 'central route registry includes public GET /api/health');
    healthCheck($connection->queries === ['SELECT 1'], 'health performs the shared SELECT 1 probe');
    healthCheck($authCalls === 0 && $csrfCalls === 0 && session_status() === PHP_SESSION_NONE, 'health requires no authentication, CSRF or session');

    $application = new Application($services->checkDatabase(...), $router);
    healthCheck($application->handle('GET', '/api/health?probe=1')->payload === $success, 'query strings preserve registered health route');
    $head = $application->handle('HEAD', '/api/health');
    ob_start();
    $head->send(true);
    healthCheck($head->status === 200 && ob_get_clean() === '', 'HEAD probes the database and emits no body');
    healthCheck($connection->queries === ['SELECT 1', 'SELECT 1', 'SELECT 1'], 'every GET/HEAD probes rather than reporting cached readiness');

    $before = count($connection->queries);
    foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
        $response = $application->handle($method, '/api/health');
        healthCheck($response->status === 405 && $response->headers['Allow'] === 'GET, HEAD', 'health method allowlist: ' . $method);
    }
    healthCheck(count($connection->queries) === $before && $authCalls === 0 && $csrfCalls === 0, 'unsupported methods perform no probe or middleware work');
    healthCheck($application->handle('GET', '/.env')->status === 404 && count($connection->queries) === $before, 'private paths stay inaccessible without a probe');
    healthCheck($application->handle('GET', '/api/auth/me')->status === 401, 'existing authentication route remains protected');

    $connection->unavailable = true;
    $unavailable = ['success' => false, 'error' => ['code' => 'SERVICE_UNAVAILABLE', 'message' => 'Service is temporarily unavailable.']];
    foreach (['GET', 'HEAD'] as $method) {
        $response = $application->handle($method, '/api/health');
        healthCheck($response->status === 503 && $response->payload === $unavailable, 'unavailable database gives sanitized 503: ' . $method);
        healthCheck(!str_contains(json_encode($response->payload, JSON_THROW_ON_ERROR), 'sentinel'), 'native database metadata is not exposed');
    }
    $connection->unavailable = false;
    $connection->result = '0';
    healthCheck($application->handle('GET', '/api/health')->status === 503, 'unexpected SELECT result is not healthy');
    $connection->noStatement = true;
    healthCheck($application->handle('GET', '/api/health')->status === 503, 'failed statement is not healthy');
    $connection->noStatement = false;
    $connection->result = 1;
    healthCheck($application->handle('GET', '/api/health')->payload === $success, 'readiness recovers after database failure');

    // Also exercise the actual bootstrap dispatch path while keeping its DB/session services lazy.
    $bootstrapped = require dirname(__DIR__) . '/bootstrap.php';
    $response = $bootstrapped->handle('POST', '/api/health');
    healthCheck($response->status === 405 && $response->headers['Allow'] === 'GET, HEAD', 'bootstrap registers health before any connection or session is needed');
    $response = $bootstrapped->handle('PUT', '/api/products');
    healthCheck($response->status === 405 && $response->headers['Allow'] === 'GET, HEAD, POST',
        'bootstrap registers business routes without loading private configuration');
    echo $checks . " health-route regression checks passed; no environment file or real database used.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof RuntimeException && str_starts_with($error->getMessage(), 'FAIL:')
        ? $error->getMessage() . "\n" : "Health regression checks could not complete; native exception details suppressed.\n");
    exit(1);
}
