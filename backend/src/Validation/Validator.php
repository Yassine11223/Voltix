<?php

declare(strict_types=1);

namespace Voltix\Validation;

use Voltix\Http\ApiException;

final class Validator
{
    public static function only(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ApiException::validation(['request' => 'Unexpected fields are not allowed.']);
        }
    }

    public static function text(mixed $value, string $field, int $maximum, bool $required = true): string
    {
        if (!is_string($value) || !preg_match('//u', $value) || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw ApiException::validation([$field => 'Use a valid text value.']);
        }
        $value = trim($value);
        $length = preg_match_all('/./us', $value);
        if (($required && $value === '') || $length > $maximum) {
            throw ApiException::validation([$field => 'This field is empty or exceeds its maximum length.']);
        }
        return $value;
    }

    public static function email(mixed $value): string
    {
        $email = strtolower(self::text($value, 'email', 254));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ApiException::validation(['email' => 'Enter a valid email address.']);
        }
        return $email;
    }

    public static function choice(mixed $value, string $field, array $choices): string
    {
        if (!is_string($value) || !in_array($value, $choices, true)) {
            throw ApiException::validation([$field => 'Choose an allowed value.']);
        }
        return $value;
    }

    public static function id(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,18}$/D', $value)
            || (strlen($value) === 19 && strcmp($value, '9223372036854775807') > 0)) {
            throw ApiException::validation(['id' => 'Use a positive PostgreSQL bigint identifier.']);
        }
        return $value;
    }

    public static function integer(mixed $value, string $field, int $minimum, int $maximum): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^-?(?:0|[1-9][0-9]{0,8})$/D', (string) $value)
            || (int) $value < $minimum || (int) $value > $maximum) {
            throw ApiException::validation([$field => 'Use an integer within the allowed range.']);
        }
        return (int) $value;
    }

    public static function boolean(mixed $value, string $field): bool
    {
        if (!is_bool($value)) {
            throw ApiException::validation([$field => 'Use a JSON boolean.']);
        }
        return $value;
    }

    /** Exact, nonnegative decimal strings: no float rounding, exponent syntax or NaN. */
    public static function decimal(mixed $value, string $field, string $maximum = '1000000000000.00'): string
    {
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,12})(?:\.([0-9]{1,2}))?$/D', $value, $parts)) {
            throw ApiException::validation([$field => 'Use a nonnegative decimal string with up to two fractional digits.']);
        }
        $normalized = $parts[1] . '.' . str_pad($parts[2] ?? '', 2, '0');
        $padded = str_pad($normalized, 16, '0', STR_PAD_LEFT);
        if (strcmp($padded, str_pad($maximum, 16, '0', STR_PAD_LEFT)) > 0) {
            throw ApiException::validation([$field => 'The amount exceeds the allowed maximum.']);
        }
        return $normalized;
    }

    public static function date(mixed $value, string $field): string
    {
        if (!is_string($value) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)
            || substr($value, 0, 4) === '0000' || ($date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value)) === false
            || $date->format('Y-m-d') !== $value) {
            throw ApiException::validation([$field => 'Use a valid YYYY-MM-DD date.']);
        }
        return $value;
    }

    public static function items(mixed $value, string $field, int $maximum = 1000): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > $maximum) {
            throw ApiException::validation([$field => 'Use a nonempty JSON array within the item limit.']);
        }
        return $value;
    }
}
