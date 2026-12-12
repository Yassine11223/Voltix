<?php

declare(strict_types=1);

// Test-only connection. Not loaded by bootstrap, the public entry point or the Admin CLI.
final class TestDatabase
{
    /** The HTTP server and race workers run with the documented deployed application's grants. */
    public static function connectAsRuntime(): PDO
    {
        $connection = self::connect();
        $connection->exec('SET ROLE voltix_test_runtime');
        return $connection;
    }

    public static function connect(): PDO
    {
        $port = getenv('VOLTIX_TEST_PORT');
        $cluster = getenv('VOLTIX_TEST_CLUSTER');
        if (!is_string($port) || !preg_match('/^[0-9]{1,5}$/D', $port) || (int) $port < 1024 || (int) $port > 65535
            || !is_string($cluster) || !preg_match('/voltix-foundation-[a-f0-9]{32}$/D', str_replace('\\', '/', $cluster))) {
            throw new RuntimeException('FAIL: Use run-integration.ps1 to create an isolated local test cluster.');
        }
        $connection = new PDO('pgsql:host=127.0.0.1;port=' . $port . ';dbname=voltix_foundation_test;sslmode=disable', 'postgres', '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_PERSISTENT => false,
                (PHP_VERSION_ID >= 80400 ? \Pdo\Pgsql::ATTR_DISABLE_PREPARES : PDO::PGSQL_ATTR_DISABLE_PREPARES) => true]);
        $target = $connection->query("SELECT current_database() AS name, host(inet_server_addr()) AS address, current_setting('data_directory') AS directory")->fetch();
        $expected = realpath($cluster . '/data');
        $actual = realpath($target['directory']);
        if ($target['name'] !== 'voltix_foundation_test' || $target['address'] !== '127.0.0.1' || $expected === false || $actual === false
            || strcasecmp(str_replace('\\', '/', $expected), str_replace('\\', '/', $actual)) !== 0) {
            throw new RuntimeException('FAIL: Disposable target checks: ' . json_encode(['name' => $target['name'] === 'voltix_foundation_test',
                'address' => $target['address'] === '127.0.0.1', 'expected_path_exists' => $expected !== false,
                'actual_path_exists' => $actual !== false, 'same_path' => $expected !== false && $actual !== false && strcasecmp($expected, $actual) === 0]));
        }
        return $connection;
    }
}
