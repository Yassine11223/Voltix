<?php

declare(strict_types=1);

namespace Voltix\Database;

use Closure;
use LogicException;
use PDO;
use Throwable;

final class Transaction
{
    /** One document per transaction. Commit failures (including deferred triggers) also roll back. */
    public static function run(PDO $connection, Closure $operation): mixed
    {
        if ($connection->inTransaction()) {
            throw new LogicException('Nested transactions are not supported; use the existing transaction.');
        }
        $connection->beginTransaction();
        try {
            $connection->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $connection->exec("SET LOCAL lock_timeout = '5s'");
            $connection->exec("SET LOCAL statement_timeout = '15s'");
            $result = $operation($connection);
            $connection->commit();
            return $result;
        } catch (Throwable $error) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $error;
        }
    }
}
