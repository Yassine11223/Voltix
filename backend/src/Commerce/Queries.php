<?php

declare(strict_types=1);

namespace Voltix\Commerce;

use Closure;
use PDO;
use Throwable;
use Voltix\Http\ApiException;
use Voltix\Validation\Validator;

final class Queries
{
    public static function rows(PDO $db, string $sql, array $params = []): array
    {
        $statement = $db->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Header balances, line details and aggregate counts must describe one committed snapshot. */
    public static function snapshot(PDO $db, Closure $read): mixed
    {
        if ($db->inTransaction()) {
            return $read();
        }
        $db->beginTransaction();
        try {
            $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $result = $read();
            $db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    /** Column, alias and prefix arguments are SQL fragments chosen by the caller's code. */
    public static function dates(array $query, string $column, string $prefix, array &$params): array
    {
        $where = [];
        if (array_key_exists('date_from', $query)) {
            $from = Validator::date($query['date_from'], 'date_from');
            $params[$prefix . '_from'] = $from;
            $where[] = "$column >= (CAST(:{$prefix}_from AS date)::timestamp AT TIME ZONE 'Africa/Cairo')";
        }
        if (array_key_exists('date_to', $query)) {
            $to = Validator::date($query['date_to'], 'date_to');
            if (isset($from) && $from > $to) {
                throw ApiException::validation(['date_to' => 'The end date must be on or after the start date.']);
            }
            $params[$prefix . '_to'] = $to;
            $where[] = "$column < ((CAST(:{$prefix}_to AS date) + 1)::timestamp AT TIME ZONE 'Africa/Cairo')";
        }
        return $where;
    }

    public static function visibleSales(array $actor, string $alias, array &$params, string $prefix = 'scope'): array
    {
        if ($actor['role_code'] === 'admin') {
            return [];
        }
        $params[$prefix . '_actor'] = (string) $actor['id'];
        return ["$alias.cashier_id = :{$prefix}_actor",
            "$alias.sold_at BETWEEN CURRENT_TIMESTAMP - INTERVAL '7 days' AND CURRENT_TIMESTAMP"];
    }

    public static function page(array $query): array
    {
        return [Validator::integer($query['page'] ?? 1, 'page', 1, 1000000),
            Validator::integer($query['per_page'] ?? 25, 'per_page', 1, 100)];
    }

    public static function paginated(PDO $db, string $orderedSql, array $params, array $query, callable $format): array
    {
        [$page, $perPage] = self::page($query);
        return self::snapshot($db, static function () use ($db, $orderedSql, $params, $page, $perPage, $format): array {
            $total = self::rows($db, "SELECT count(*) AS total FROM ($orderedSql) AS filtered", $params)[0]['total'];
            $rows = self::rows($db, $orderedSql . ' LIMIT :page_size OFFSET :page_offset',
                $params + ['page_size' => $perPage, 'page_offset' => ($page - 1) * $perPage]);
            return ['items' => array_map($format, $rows), 'page' => $page, 'per_page' => $perPage, 'total' => self::countInt($total)];
        });
    }

    public static function exportRows(PDO $db, string $sql, array $params = []): array
    {
        $rows = self::rows($db, $sql . ' LIMIT 10001', $params);
        if (count($rows) > 10000) {
            throw new ApiException(422, 'EXPORT_LIMIT', 'Narrow the filters to export at most 10000 rows.');
        }
        return $rows;
    }

    public static function countInt(mixed $value): int
    {
        $digits = ltrim((string) $value, '-');
        if (!ctype_digit($digits) || strlen($digits) > 16 || (strlen($digits) === 16 && strcmp($digits, '9007199254740991') > 0)) {
            throw new ApiException(409, 'COUNT_OUT_OF_RANGE', 'A quantity exceeds the supported integer range.');
        }
        return (int) $value;
    }
}
