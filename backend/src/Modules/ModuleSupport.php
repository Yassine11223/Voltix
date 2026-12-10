<?php

declare(strict_types=1);

namespace Voltix\Modules;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOStatement;
use Voltix\Http\ApiException;

final class ModuleSupport
{
    public static function timestamp(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (new DateTimeImmutable($value))->format('Y-m-d\TH:i:s.uP');
    }

    public static function positiveId(mixed $value, string $field = 'id'): string
    {
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,18}$/D', $value)
            || (strlen($value) === 19 && strcmp($value, '9223372036854775807') > 0)) {
            throw ApiException::validation([$field => 'Use a positive PostgreSQL bigint identifier.']);
        }

        return $value;
    }

    public static function optionalId(array $input, string $field): ?string
    {
        if (!array_key_exists($field, $input) || $input[$field] === null) {
            return null;
        }

        return self::positiveId($input[$field], $field);
    }

    public static function integer(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]{0,18})$/D', $value)) {
            return (int) $value;
        }

        throw ApiException::validation([$field => 'Use a whole-number value.']);
    }

    public static function exactDecimal(mixed $value, string $field, string $maximum): string
    {
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,12})(?:\.([0-9]{1,2}))?$/D', $value, $parts)) {
            throw ApiException::validation([$field => 'Use a nonnegative decimal string with up to two fractional digits.']);
        }

        $normalized = $parts[1] . '.' . str_pad($parts[2] ?? '', 2, '0');
        if (self::compareDecimal($normalized, $maximum) > 0) {
            throw ApiException::validation([$field => 'The amount exceeds the allowed maximum.']);
        }

        return $normalized;
    }

    public static function compareDecimal(string $left, string $right): int
    {
        [$leftWhole, $leftFraction] = array_pad(explode('.', $left, 2), 2, '00');
        [$rightWhole, $rightFraction] = array_pad(explode('.', $right, 2), 2, '00');
        $wholeComparison = strlen($leftWhole) <=> strlen($rightWhole);
        if ($wholeComparison !== 0) {
            return $wholeComparison;
        }
        $wholeComparison = strcmp($leftWhole, $rightWhole);
        if ($wholeComparison !== 0) {
            return $wholeComparison <=> 0;
        }

        return strcmp(str_pad($leftFraction, 2, '0'), str_pad($rightFraction, 2, '0')) <=> 0;
    }

    public static function money(mixed $value): string
    {
        $text = (string) $value;
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '00');
        return $whole . '.' . str_pad(substr($fraction, 0, 2), 2, '0');
    }

    public static function searchPattern(string $value): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value) . '%';
    }

    public static function execute(PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $name => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_bool($value) => PDO::PARAM_BOOL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };
            $statement->bindValue(':' . $name, $value, $type);
        }
        $statement->execute();
    }

    public static function dateStart(string $date): string
    {
        return $date . ' 00:00:00 Africa/Cairo';
    }

    public static function dateEndExclusive(string $date): string
    {
        $next = (new DateTimeImmutable($date, new DateTimeZone('Africa/Cairo')))->modify('+1 day');
        return $next->format('Y-m-d') . ' 00:00:00 Africa/Cairo';
    }

    public static function dateTodayCairo(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d');
    }

    public static function phone(string $value): bool
    {
        if (!preg_match('/^\+?[0-9[:space:]()-]+$/D', $value)) {
            return false;
        }
        $digits = preg_replace('/[^0-9]/', '', $value) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (preg_match('/^01[0-9]{9}$/D', $digits)) {
            $digits = '20' . substr($digits, 1);
        }

        return preg_match('/^[0-9]{7,15}$/D', $digits) === 1;
    }

    public static function publicRow(array $row, bool $admin, array $fields): array
    {
        $result = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $row)) {
                $result[$field] = $row[$field];
            }
        }
        foreach (['id', 'product_id', 'category_id', 'supplier_id', 'actor_id', 'sale_item_id', 'receipt_item_id', 'return_item_id', 'received_by_id', 'reviewed_by_id'] as $field) {
            if (array_key_exists($field, $result) && $result[$field] !== null) {
                $result[$field] = (string) $result[$field];
            }
        }
        foreach (['created_at', 'updated_at', 'occurred_at', 'recorded_at', 'received_at', 'submitted_at', 'reviewed_at'] as $field) {
            if (array_key_exists($field, $result)) {
                $result[$field] = self::timestamp($result[$field]);
            }
        }

        return $result;
    }
}
