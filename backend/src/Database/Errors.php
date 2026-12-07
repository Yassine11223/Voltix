<?php

declare(strict_types=1);

namespace Voltix\Database;

use PDOException;
use Voltix\Http\ApiException;

final class Errors
{
    public static function translate(#[\SensitiveParameter] PDOException $error): ApiException
    {
        // Inspect SQLSTATE only. Never return or log native messages, SQL, bindings or traces.
        return match ((string) $error->getCode()) {
            '23505' => new ApiException(409, 'DUPLICATE_RECORD', 'A record with these unique fields already exists.'),
            '23503', '23001' => new ApiException(409, 'RELATED_RECORD', 'The change conflicts with related records.'),
            '23514' => new ApiException(409, 'CONSTRAINT_VIOLATION', 'The change violates a database business rule.'),
            '42501' => ApiException::forbidden(),
            '40001', '40P01', '55P03' => new ApiException(409, 'TRANSACTION_CONFLICT', 'A concurrent change prevented this operation. Refresh before retrying.'),
            '08000', '08001', '08003', '08006', '08007', '57P01', '57014', '53300' => ApiException::unavailable(),
            default => new ApiException(500, 'INTERNAL_ERROR', 'An internal server error occurred.'),
        };
    }
}
