<?php

declare(strict_types=1);

namespace Voltix\Auth;

use Voltix\Http\ApiException;

final class Passwords
{
    // Discarded-secret seed encoding used only for unknown-account verification.
    public const DUMMY_HASH = '$2a$12$7Pbk40AK2TK2wqfmboTcQe6lv9bMuNOha/1A8KECZC43f5p4Kt4bS';

    public static function validate(#[\SensitiveParameter] mixed $password): string
    {
        if (!is_string($password) || !preg_match('//u', $password)
            || preg_match('/[\x00-\x1f\x7f]/', $password) || preg_match_all('/./us', $password) < 12 || strlen($password) > 72) {
            throw ApiException::validation(['password' => 'Use at least 12 characters and at most 72 UTF-8 bytes without control characters.']);
        }
        return $password; // Never trim or normalize passwords.
    }

    public static function hash(#[\SensitiveParameter] string $password): string
    {
        self::validate($password);
        return self::rehashVerified($password);
    }

    /** Only for a password already verified against an existing hash; preserve legacy login compatibility. */
    public static function rehashVerified(#[\SensitiveParameter] string $password): string
    {
        return password_hash($password, self::algorithm(), self::options());
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algorithm(), self::options());
    }

    private static function algorithm(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    private static function options(): array
    {
        return defined('PASSWORD_ARGON2ID') ? ['memory_cost' => 65536, 'time_cost' => 3, 'threads' => 1] : ['cost' => 12];
    }
}
