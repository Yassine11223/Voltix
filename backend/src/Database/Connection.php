<?php

declare(strict_types=1);

namespace Voltix\Database;

use PDO;
use PDOException;
use Voltix\Config\DatabaseConfig;

require_once __DIR__ . '/ConnectionFailure.php';

final class Connection
{
    public static function open(DatabaseConfig $configuration): PDO
    {
        if (!extension_loaded('pdo_pgsql')) {
            throw ConnectionFailure::driverMissing();
        }

        try {
            return new PDO(
                $configuration->dsn(),
                $configuration->username(),
                $configuration->password(),
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    // Keep native parameter binding, without PREPARE/DEALLOCATE round trips
                    // for the short-lived statements used by these request-scoped connections.
                    (PHP_VERSION_ID >= 80400 ? \Pdo\Pgsql::ATTR_DISABLE_PREPARES : PDO::PGSQL_ATTR_DISABLE_PREPARES) => true,
                    PDO::ATTR_PERSISTENT => false,
                    PDO::ATTR_TIMEOUT => $configuration->timeout(),
                ],
            );
        } catch (PDOException $error) {
            // Do not retain/log the original exception: libpq errors can contain
            // connection metadata. Username and password are never part of our DSN.
            throw ConnectionFailure::fromPdo($error);
        }
    }

    public static function check(DatabaseConfig $configuration): void
    {
        self::probe(self::open($configuration));
    }

    /** Reuse the readiness query with an existing configured connection, including injected local test PDOs. */
    public static function probe(PDO $connection): void
    {
        try {
            $statement = $connection->query('SELECT 1');
            if ($statement === false || (string) $statement->fetchColumn() !== '1') {
                throw ConnectionFailure::queryFailed();
            }
        } catch (PDOException $error) {
            throw ConnectionFailure::fromPdo($error, true);
        }
    }
}
