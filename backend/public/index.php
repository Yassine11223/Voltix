<?php

declare(strict_types=1);

use Voltix\Http\JsonResponse;
use Voltix\Http\ApiException;
use Voltix\Http\Request;

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('zend.exception_ignore_args', '1');
error_reporting(E_ALL);

require_once dirname(__DIR__) . '/src/Http/JsonResponse.php';

set_error_handler(static function (int $severity): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }

    // Warnings become caught errors without keeping potentially sensitive warning text.
    throw new ErrorException('A server error occurred.', 0, $severity);
});

try {
    if (PHP_VERSION_ID < 80200) {
        throw new RuntimeException('PHP 8.2 or later is required.');
    }

    $application = require dirname(__DIR__) . '/bootstrap.php';
    $response = $application->dispatch(Request::fromGlobals());
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $response->send(($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD');
} catch (ApiException $error) {
    $error->response()->send(($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD');
} catch (Throwable) {
    error_log('Voltix API: an unexpected server error occurred.');
    JsonResponse::error('INTERNAL_ERROR', 'An internal server error occurred.', 500)
        ->send(($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD');
}
