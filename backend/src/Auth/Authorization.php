<?php

declare(strict_types=1);

namespace Voltix\Auth;

use Voltix\Http\ApiException;

final class Authorization
{
    /** Every listed permission is required; role/permission data comes from PostgreSQL. */
    public static function requireAccess(array $user, array $permissions = [], array $roles = []): void
    {
        if (($user['status'] ?? '') !== 'active' || !in_array($user['role_code'] ?? '', ['admin', 'staff'], true)) {
            throw ApiException::unauthorized();
        }
        if (($roles !== [] && !in_array($user['role_code'], $roles, true))
            || array_diff($permissions, $user['permissions'] ?? []) !== []) {
            throw ApiException::forbidden();
        }
    }

    public static function version(array $user): string
    {
        // Account updates and a new sign-in revoke older sessions, including suspend/reactivate cycles.
        return hash('sha256', $user['password_hash'] . '|' . $user['role_code'] . '|' . $user['status'] . '|' . $user['updated_at']);
    }
}
