<?php

declare(strict_types=1);

// Private command, never an HTTP debug endpoint.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
error_reporting(E_ALL);

set_error_handler(static function (int $severity): bool {
    if (!(error_reporting() & $severity)) {
        return true;
    }
    throw new ErrorException('A diagnostic runtime operation failed.', 0, $severity);
});

$report = ['success' => false, 'stage' => 'runtime', 'checks' => []];

function finishDiagnostic(array $report, string $category, string $explanation, bool $success = false): never
{
    $report['success'] = $success;
    $report['category'] = $category;
    $report['explanation'] = $explanation;
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($success ? 0 : 1);
}

try {
    if (PHP_VERSION_ID < 80200) {
        finishDiagnostic($report, 'PHP_VERSION', 'Run this command using PHP 8.2 or later.');
    }
    require_once dirname(__DIR__) . '/src/Config/Environment.php';
    require_once dirname(__DIR__) . '/src/Config/DatabaseConfig.php';
    require_once dirname(__DIR__) . '/src/Database/Connection.php';

    $report['checks']['runtime'] = [
        'php_version' => PHP_VERSION,
        'pdo_pgsql' => extension_loaded('pdo_pgsql'),
        'openssl' => extension_loaded('openssl'),
    ];
    if (!extension_loaded('pdo_pgsql')) {
        finishDiagnostic($report, 'DRIVER_MISSING', 'Enable PDO_PGSQL in the PHP executable used for this command and the API server.');
    }

    $report['stage'] = 'environment';
    $path = \Voltix\Config\Environment::rootPath();
    $report['checks']['root_env'] = [
        'exists' => is_file($path),
        'readable' => is_readable($path),
        'loaded' => false,
        'path_anchored_to_repository' => true,
    ];
    try {
        $sources = \Voltix\Config\Environment::loadRoot();
    } catch (RuntimeException) {
        finishDiagnostic($report, 'ENV_FILE_INVALID', 'The repository-root .env could not be read or parsed. Check duplicate keys, unmatched quotes, and KEY=value syntax. No file contents were printed.');
    }
    $report['checks']['root_env']['loaded'] = is_file($path);
    $missing = [];
    $overrides = [];
    foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_SSLMODE', 'DB_SSLROOTCERT', 'DB_CONNECT_TIMEOUT'] as $key) {
        try {
            \Voltix\Config\Environment::required($key);
            $present = true;
        } catch (RuntimeException) {
            $present = false;
            $missing[] = $key;
        }
        $metadata = $sources[$key] ?? ['source' => getenv($key) === false ? 'missing' : 'process', 'matches_file' => null];
        $report['checks']['variables'][$key] = ['present' => $present] + $metadata;
        if ($metadata['source'] === 'process' && $metadata['matches_file'] === false) {
            $overrides[] = $key;
        }
    }
    $report['checks']['process_overrides_differing_from_file'] = $overrides;
    if ($missing !== []) {
        finishDiagnostic($report, 'CONFIG_MISSING', 'Required configuration is absent or empty. See only the variable names marked present=false above; values are never printed.');
    }

    $report['stage'] = 'configuration';
    try {
        $configuration = \Voltix\Config\DatabaseConfig::fromEnvironment();
    } catch (RuntimeException $error) {
        // Exact matches to our own fixed validation messages; never echo arbitrary exceptions.
        [$category, $explanation] = match ($error->getMessage()) {
            'Database host configuration is invalid.' =>
                ['CONFIG_HOST', 'DB_HOST must be a DNS hostname, not a URL, multi-host list or connection string.'],
            'This backend requires the configured review database.' =>
                ['CONFIG_DATABASE', 'DB_NAME must select the existing review database required by Part 1.'],
            'Database TLS requires full certificate verification.' =>
                ['CONFIG_TLS_MODE', 'DB_SSLMODE must be verify-full. TLS verification will not be disabled.'],
            'A readable absolute CA bundle path is required.' =>
                ['CONFIG_CA_PATH', 'DB_SSLROOTCERT must be a readable absolute local file path without semicolons or newlines. Quotes are removed by the environment loader, and backslashes remain literal.'],
            'Database numeric configuration is invalid.' =>
                ['CONFIG_NUMBER', 'Check DB_PORT (1-65535) and DB_CONNECT_TIMEOUT (2-30) for integer values.'],
            default => ['CONFIG_INVALID', 'Database configuration failed local validation.'],
        };
        finishDiagnostic($report, $category, $explanation);
    }
    $report['checks']['password_passed_unchanged'] = hash_equals(
        \Voltix\Config\Environment::required('DB_PASSWORD'),
        $configuration->password(),
    );
    $report['checks']['tls_mode'] = 'verify-full';

    $report['stage'] = 'certificate';
    $contents = file_get_contents(\Voltix\Config\Environment::required('DB_SSLROOTCERT'));
    $count = substr_count($contents, '-----BEGIN CERTIFICATE-----');
    $parseable = null;
    if (extension_loaded('openssl')) {
        $parseable = @openssl_x509_read($contents) !== false;
        while (openssl_error_string() !== false) {
            // Discard OpenSSL's raw error queue; never output its contents.
        }
    }
    unset($contents);
    $report['checks']['ca_bundle'] = [
        'readable' => true,
        'pem_certificates' => $count,
        'first_certificate_parseable' => $parseable,
    ];
    if ($count === 0 || $parseable === false) {
        finishDiagnostic($report, 'CA_PEM_INVALID', 'The CA file exists but does not contain a parseable PEM certificate. It may be an HTML download/error page or an unsupported certificate format. Obtain a trusted PEM CA bundle; keep verify-full.');
    }

    $report['stage'] = 'connection_and_select_1';
    \Voltix\Database\Connection::check($configuration);
    finishDiagnostic($report, 'OK', 'The shared PDO connection passed verified TLS/authentication and SELECT 1. No application tables were read or changed.', true);
} catch (\Voltix\Database\ConnectionFailure $error) {
    // This exception contains only fixed allowlisted text, without the native exception.
    finishDiagnostic($report, $error->category, $error->getMessage());
} catch (Throwable) {
    finishDiagnostic($report, 'DIAGNOSTIC_FAILED', 'The diagnostic failed unexpectedly at the reported stage. No raw warning, exception, trace, file path or configuration value was printed.');
}
