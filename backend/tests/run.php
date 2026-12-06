<?php

declare(strict_types=1);

// Offline tests only: never load the repository .env, open PDO, or execute SQL.
if (PHP_VERSION_ID < 80200) {
    fwrite(STDERR, "PHP 8.2 or later is required.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/src/Config/Environment.php';
require_once dirname(__DIR__) . '/src/Config/DatabaseConfig.php';
require_once dirname(__DIR__) . '/src/Database/ConnectionFailure.php';
require_once dirname(__DIR__) . '/src/Http/JsonResponse.php';
require_once dirname(__DIR__) . '/src/Application.php';

use Voltix\Application;
use Voltix\Config\DatabaseConfig;
use Voltix\Config\Environment;
use Voltix\Database\ConnectionFailure;
use Voltix\Http\JsonResponse;

$passed = 0;
$failure = null;
$prefix = 'VOLTIX_TEST_' . strtoupper(bin2hex(random_bytes(6)));
$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'voltix-backend-tests-' . bin2hex(random_bytes(8));
$savedEnvironment = [];
$savedEnvArray = [];
$savedErrorLog = ini_get('error_log');

function check(bool $condition, string $name): void
{
    global $passed, $failure;
    if (!$condition) {
        $failure = 'FAIL: ' . $name;
        throw new RuntimeException($failure);
    }
    $passed++;
}

function rejects(Closure $operation, string $name): void
{
    try {
        $operation();
    } catch (RuntimeException) {
        check(true, $name);
        return;
    }
    check(false, $name);
}

function setTestEnvironment(string $name, string|false $value): void
{
    global $savedEnvironment, $savedEnvArray;
    if (!array_key_exists($name, $savedEnvironment)) {
        $savedEnvironment[$name] = getenv($name);
        $savedEnvArray[$name] = [
            'exists' => array_key_exists($name, $_ENV),
            'value' => $_ENV[$name] ?? null,
        ];
    }
    if ($value === false) {
        putenv($name);
        unset($_ENV[$name]);
    } else {
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
    }
}

try {
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Test directory could not be created.');
    }
    ini_set('error_log', $directory . DIRECTORY_SEPARATOR . 'errors.log');

    $literal = '  literal # $VALUE C:\files $(never-executed)  ';
    foreach (['_LITERAL', '_BARE', '_EXTERNAL', '_BROKEN', '_ATOMIC', '_BOM'] as $key) {
        setTestEnvironment($prefix . $key, false);
    }
    setTestEnvironment($prefix . '_EXTERNAL', 'process-value');
    $file = $directory . DIRECTORY_SEPARATOR . 'fixture.env';
    file_put_contents($file, "# Full-line comment\r\n"
        . $prefix . "_LITERAL='" . $literal . "'\r\n"
        . $prefix . "_BARE=literal#hash=value\r\n"
        . $prefix . "_EXTERNAL=file-value\r\n");
    $sources = Environment::load($file);
    check(getenv($prefix . '_LITERAL') === $literal, 'quoted whitespace, hashes, dollars and backslashes are literal');
    check(getenv($prefix . '_BARE') === 'literal#hash=value', 'bare hashes and equals signs survive');
    check(getenv($prefix . '_EXTERNAL') === 'process-value', 'inherited environment takes precedence');
    check($sources[$prefix . '_EXTERNAL'] === ['source' => 'process', 'matches_file' => false],
        'diagnostic metadata identifies differing process overrides');
    check($sources[$prefix . '_LITERAL'] === ['source' => 'root_file', 'matches_file' => true]
        && !str_contains(json_encode($sources), $literal), 'environment metadata contains origins, never values');
    $originalDirectory = getcwd();
    try {
        chdir($directory);
        check(str_replace('\\', '/', Environment::rootPath()) === str_replace('\\', '/', dirname(__DIR__, 2) . '/.env'),
            'root environment path does not depend on working directory');
    } finally {
        chdir($originalDirectory);
    }

    file_put_contents($file, "\xEF\xBB\xBF" . $prefix . "_BOM=loaded\r\n");
    Environment::load($file);
    check(getenv($prefix . '_BOM') === 'loaded', 'UTF-8 BOM and Windows line endings work');
    Environment::load($directory . DIRECTORY_SEPARATOR . 'missing.env');
    check(getenv($prefix . '_EXTERNAL') === 'process-value', 'missing local file leaves process configuration intact');

    file_put_contents($file, $prefix . "_ATOMIC=must-not-load\nmalformed-private-value\n");
    rejects(static fn () => Environment::load($file), 'malformed environment syntax is rejected');
    check(getenv($prefix . '_ATOMIC') === false, 'malformed files cannot partially publish variables');
    file_put_contents($file, $prefix . "_BROKEN=one\n" . $prefix . "_BROKEN=two\n");
    rejects(static fn () => Environment::load($file), 'duplicate environment keys are rejected');
    file_put_contents($file, $prefix . "_BROKEN='unclosed\n");
    rejects(static fn () => Environment::load($file), 'unclosed environment quotes are rejected');
    file_put_contents($file, $prefix . "_BROKEN=value\0extra\n");
    rejects(static fn () => Environment::load($file), 'null bytes in environment files are rejected');

    $certificate = $directory . DIRECTORY_SEPARATOR . "trusted bundle's.pem";
    file_put_contents($certificate, 'Offline fixture, not a real CA certificate.');
    $password = 'offline-only$#;=\path "quote"';
    foreach ([
        'DB_HOST' => 'offline-neon.example',
        'DB_PORT' => '5432',
        'DB_NAME' => 'voltix_review',
        'DB_USER' => 'offline_role',
        'DB_PASSWORD' => $password,
        'DB_SSLMODE' => 'verify-full',
        'DB_SSLROOTCERT' => $certificate,
        'DB_CONNECT_TIMEOUT' => '10',
    ] as $key => $value) {
        setTestEnvironment($key, $value);
    }
    $configuration = DatabaseConfig::fromEnvironment();
    check(str_contains($configuration->dsn(), 'sslmode=verify-full'), 'DSN always verifies TLS and hostname');
    check(str_contains($configuration->dsn(), "sslrootcert='") && str_contains($configuration->dsn(), "\\'"),
        'certificate paths are quoted and apostrophes escaped for libpq');
    check(!str_contains($configuration->dsn(), 'password=') && !str_contains($configuration->dsn(), $password),
        'credentials are excluded from the DSN');
    check($configuration->password() === $password && $configuration->username() === 'offline_role',
        'credentials remain unchanged for separate PDO arguments');
    check($configuration->timeout() === 10, 'connection timeout is configured');
    check(json_encode($configuration) === '{}', 'configuration cannot JSON-serialize credentials');
    ob_start();
    var_dump($configuration);
    $debug = ob_get_clean();
    check(!str_contains($debug, $password) && !str_contains($debug, 'offline_role')
        && !str_contains($debug, 'offline-neon.example'), 'debug representation redacts connection details');

    foreach (['disable', 'allow', 'prefer', 'require', 'verify-ca'] as $mode) {
        setTestEnvironment('DB_SSLMODE', $mode);
        rejects(static fn () => DatabaseConfig::fromEnvironment(), 'TLS downgrade is rejected');
    }
    setTestEnvironment('DB_SSLMODE', 'verify-full');
    setTestEnvironment('DB_HOST', 'offline.example;sslmode=disable');
    rejects(static fn () => DatabaseConfig::fromEnvironment(), 'host DSN injection is rejected');
    setTestEnvironment('DB_HOST', 'offline-neon.example');
    setTestEnvironment('DB_NAME', 'another_database');
    rejects(static fn () => DatabaseConfig::fromEnvironment(), 'other databases cannot be targeted by Part 1');
    setTestEnvironment('DB_NAME', 'voltix_review');
    foreach (['0', '65536', '5432;sslmode=disable', '5.5'] as $port) {
        setTestEnvironment('DB_PORT', $port);
        rejects(static fn () => DatabaseConfig::fromEnvironment(), 'invalid port is rejected');
    }
    setTestEnvironment('DB_PORT', '5432');
    foreach (['0', '31', '1.5'] as $timeout) {
        setTestEnvironment('DB_CONNECT_TIMEOUT', $timeout);
        rejects(static fn () => DatabaseConfig::fromEnvironment(), 'invalid connection timeout is rejected');
    }
    setTestEnvironment('DB_CONNECT_TIMEOUT', '10');
    foreach (['relative.pem', $directory . DIRECTORY_SEPARATOR . 'missing.pem'] as $path) {
        setTestEnvironment('DB_SSLROOTCERT', $path);
        rejects(static fn () => DatabaseConfig::fromEnvironment(), 'missing or relative CA path is rejected');
    }
    $unsafePath = $directory . DIRECTORY_SEPARATOR . 'ca;sslmode=disable.pem';
    file_put_contents($unsafePath, 'Offline fixture.');
    setTestEnvironment('DB_SSLROOTCERT', $unsafePath);
    rejects(static fn () => DatabaseConfig::fromEnvironment(), 'CA path cannot inject PDO DSN options');
    setTestEnvironment('DB_SSLROOTCERT', $certificate);
    setTestEnvironment('DB_PASSWORD', false);
    rejects(static fn () => DatabaseConfig::fromEnvironment(), 'missing credentials fail closed');
    setTestEnvironment('DB_PASSWORD', $password);

    foreach (["'", '"'] as $quote) {
        setTestEnvironment('DB_PASSWORD', false);
        $quotedPassword = '  offline $literal#=;\path "double" and single' . "'" . '  ';
        file_put_contents($file, 'DB_PASSWORD=' . $quote . $quotedPassword . $quote . "\r\n");
        Environment::load($file);
        check(DatabaseConfig::fromEnvironment()->password() === $quotedPassword,
            'single and double quoted passwords reach configuration unchanged');
    }
    setTestEnvironment('DB_PASSWORD', $password);

    foreach ([
        ['password authentication failed for user "sensitive-role"', 'AUTHENTICATION_FAILED'],
        ['database "sensitive-db" does not exist', 'DATABASE_NOT_FOUND'],
        ['role "sensitive-role" does not exist', 'AUTHENTICATION_FAILED'],
        ['root certificate file "sensitive-path" does not exist', 'TLS_CA_FILE'],
        ['could not read certificate file', 'TLS_CA_FILE'],
        ['SSL error: certificate verify failed', 'TLS_CERTIFICATE'],
        ['server certificate does not match host name "sensitive-host"', 'TLS_HOSTNAME'],
        ['server does not support SSL, but SSL was required', 'TLS_UNSUPPORTED'],
        ['SSL SYSCALL error: connection closed', 'TLS_HANDSHAKE'],
        ['invalid connection option "sensitive-option"', 'DSN_INVALID'],
        ['timeout expired', 'CONNECTION_TIMEOUT'],
        ['could not translate host name "sensitive-host"', 'DNS_FAILED'],
        ['connection refused', 'CONNECTION_REFUSED'],
        ['network is unreachable', 'NETWORK_FAILED'],
        ['no pg_hba.conf entry for host "sensitive-host"', 'ACCESS_DENIED'],
        ['endpoint is disabled', 'ENDPOINT_UNAVAILABLE'],
        ['unrecognized native error', 'CONNECTION_FAILED_UNCLASSIFIED'],
    ] as [$nativeMessage, $expectedCategory]) {
        $native = new PDOException($nativeMessage . ' secret=' . $password);
        $failureDetails = ConnectionFailure::fromPdo($native);
        check($failureDetails->category === $expectedCategory, 'native error signature receives the expected safe category');
        check($failureDetails->getPrevious() === null
            && !str_contains($failureDetails->getMessage(), $password)
            && !str_contains($failureDetails->getMessage(), 'sensitive-')
            && !str_contains(json_encode($failureDetails), $password),
            'classified error retains no native exception or sensitive text');
    }
    check(ConnectionFailure::fromPdo(new PDOException('unrecognized native error'), true)->category === 'QUERY_FAILED',
        'unrecognized query failures are distinguished from startup failures');
    check(ConnectionFailure::driverMissing()->category === 'DRIVER_MISSING', 'missing PDO driver has a safe category');
    $classifiedApplication = new Application(static function () use ($password): void {
        throw ConnectionFailure::fromPdo(new PDOException('password authentication failed for user ' . $password));
    });
    $classifiedResponse = $classifiedApplication->handle('GET', '/api/health');
    check($classifiedResponse->status === 503 && !str_contains(json_encode($classifiedResponse->payload), 'AUTHENTICATION_FAILED'),
        'HTTP health response stays generic even when a local diagnostic category exists');

    $probes = 0;
    $app = new Application(static function () use (&$probes): void {
        $probes++;
    });
    $response = $app->handle('GET', '/api/health');
    check($response->status === 200 && $response->payload === ['success' => true, 'data' => ['status' => 'ok']],
        'successful database probe returns the documented health response');
    check($app->handle('GET', '/api/health?probe=1')->status === 200, 'query string does not change route matching');
    check($app->handle('HEAD', '/api/health')->status === 200, 'HEAD performs the readiness probe');
    $before = $probes;
    $response = $app->handle('POST', '/api/health');
    check($response->status === 405 && $response->headers['Allow'] === 'GET, HEAD', 'unsupported methods return 405 and Allow');
    check($app->handle('GET', '/api/products')->status === 404, 'unimplemented feature APIs return 404');
    foreach (['/.env', '/.env.example', '/backend/bootstrap.php', '/database/schema.sql', '/.git/config', '/api/health/'] as $path) {
        check($app->handle('GET', $path)->status === 404, 'private or unknown paths return 404');
    }
    check($probes === $before, 'unmatched routes and disallowed methods never open a database');
    $unavailable = new Application(static function () use ($password): void {
        throw new RuntimeException('offline-neon.example offline_role ' . $password);
    });
    $response = $unavailable->handle('GET', '/api/health');
    check($response->status === 503 && $response->payload['error']['code'] === 'SERVICE_UNAVAILABLE',
        'failed database probes return 503');
    $json = json_encode($response->payload, JSON_THROW_ON_ERROR);
    $logged = file_get_contents($directory . DIRECTORY_SEPARATOR . 'errors.log');
    check(!str_contains($json . $logged, $password) && !str_contains($json . $logged, 'offline-neon.example')
        && !str_contains($json . $logged, 'offline_role'), 'response and application logs do not expose failure details');
    $unexpected = new Application(static function (): void {
        throw new LogicException('offline programming error');
    });
    try {
        $unexpected->handle('GET', '/api/health');
        check(false, 'unexpected errors reach the front controller');
    } catch (LogicException) {
        check(true, 'unexpected errors reach the front controller');
    }
    ob_start();
    JsonResponse::success(['status' => 'ok'])->send();
    $body = ob_get_clean();
    check(json_decode($body, true, flags: JSON_THROW_ON_ERROR) === ['success' => true, 'data' => ['status' => 'ok']],
        'response emitter produces valid JSON');
    ob_start();
    JsonResponse::success(['status' => 'ok'])->send(true);
    check(ob_get_clean() === '', 'HEAD emits no response body');
} catch (Throwable) {
    // Fixed text only, even if a test unexpectedly fails while handling a secret.
    $failure ??= 'Offline tests could not complete. Inspect backend/tests/run.php locally; no exception values were printed.';
} finally {
    foreach ($savedEnvironment as $name => $value) {
        if ($value === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
        if ($savedEnvArray[$name]['exists']) {
            $_ENV[$name] = $savedEnvArray[$name]['value'];
        } else {
            unset($_ENV[$name]);
        }
    }
    ini_set('error_log', $savedErrorLog);
    // Remove only the files made in this test's uniquely named temporary directory.
    foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $fixture) {
        unlink($fixture);
    }
    if (is_dir($directory)) {
        rmdir($directory);
    }
}

if ($failure !== null) {
    fwrite(STDERR, $failure . "\n");
    exit(1);
}

echo $passed . " offline checks passed; no database connection or SQL was used.\n";
