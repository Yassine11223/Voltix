<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
error_reporting(E_ALL);
require_once dirname(__DIR__) . '/autoload.php';

use Voltix\Config\DatabaseConfig;
use Voltix\Config\Environment;
use Voltix\Database\Connection;
use Voltix\Database\Errors;
use Voltix\Http\ApiException;
use Voltix\Users\InitialAdmin;
use Voltix\Users\PostgresUsers;

set_error_handler(static function (int $severity): bool {
    if (!(error_reporting() & $severity)) {
        return true;
    }
    throw new ErrorException('Admin initialization failed.', 0, $severity);
});

try {
    $options = getopt('', ['email:', 'employee-code:', 'name:', 'password-stdin', 'reset-password', 'help']);
    if (isset($options['help'])) {
        echo "CLI only: --email=EMAIL --password-stdin [--reset-password] [--employee-code=CODE --name=NAME]\n"
            . "Provide the password through stdin, never a command argument. Use init-admin.ps1 for a hidden Windows prompt.\n"
            . "Existing Admins are unchanged unless --reset-password is supplied. Setup never promotes Staff.\n";
        exit(0);
    }
    foreach (array_slice($argv, 1) as $argument) {
        if (!preg_match('/^--(?:(?:email|employee-code|name)=.+|password-stdin|reset-password)$/D', $argument)) {
            throw new ApiException(422, 'INVALID_OPTIONS', 'Use --help for accepted options.');
        }
    }
    if (!isset($options['password-stdin']) || !is_string($options['email'] ?? null)
        || (isset($options['employee-code']) && !is_string($options['employee-code']))
        || (isset($options['name']) && !is_string($options['name']))) {
        throw new ApiException(422, 'INVALID_OPTIONS', 'Provide --email and --password-stdin. Use --help for instructions.');
    }
    $input = stream_get_contents(STDIN, 1024);
    if ($input === false) {
        throw new ApiException(422, 'INVALID_PASSWORD_INPUT', 'The password could not be read.');
    }
    $password = preg_replace('/\r?\n\z/', '', $input);
    unset($input);
    Environment::loadRoot();
    $users = new PostgresUsers(Connection::open(DatabaseConfig::fromEnvironment()));
    $result = (new InitialAdmin($users))->initialize($options['email'], $options['employee-code'] ?? '',
        $options['name'] ?? '', $password, isset($options['reset-password']));
    unset($password);
    echo json_encode(['success' => true, 'data' => $result], JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    $safe = match (true) {
        $error instanceof ApiException => $error,
        $error instanceof PDOException => Errors::translate($error),
        default => ApiException::unavailable(),
    };
    fwrite(STDERR, json_encode($safe->response()->payload, JSON_THROW_ON_ERROR) . "\n");
    exit(1);
}
