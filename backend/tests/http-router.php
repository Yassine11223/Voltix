<?php

declare(strict_types=1);

// Outside the document root. Used only by the disposable-cluster HTTP tests.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('zend.exception_ignore_args', '1');
require_once dirname(__DIR__) . '/autoload.php';
require_once __DIR__ . '/TestDatabase.php';

use Voltix\Application;
use Voltix\Auth\NativeSession;
use Voltix\Config\SessionConfig;
use Voltix\Http\JsonResponse;
use Voltix\Http\Request;
use Voltix\Http\Router;
use Voltix\Services;

try {
    $connection = TestDatabase::connectAsRuntime();
    $services = new Services($connection, new NativeSession(new SessionConfig(false)));
    $router = new Router($services->currentUser(...), static fn (Request $request) => $services->session()->verifyCsrf($request->header('X-CSRF-Token')));
    (require dirname(__DIR__) . '/routes.php')($router, $services);
    $router->add('GET', '/api/test/error', static function (): never { throw new LogicException('private sentinel exception'); }, public: true);
    $application = new Application($services->checkDatabase(...), $router);
    $response = $application->dispatch(Request::fromGlobals());
} catch (Throwable) {
    $response = JsonResponse::error('INTERNAL_ERROR', 'An internal server error occurred.', 500);
}
if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
$response->send(($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD');
