<?php

declare(strict_types=1);

namespace Voltix\Auth;

use PDO;
use Voltix\Http\ApiException;

final class ActorGuard
{
    public static function require(PDO $connection, array $actor, array $permissions, array $roles = []): array
    {
        $statement = $connection->prepare('SELECT id, password_hash, role_code, status, updated_at
            FROM voltix.users WHERE id = :id FOR SHARE');
        $statement->execute(['id' => (string) $actor['id']]);
        $current = $statement->fetch();
        if ($current === false || ($current['status'] ?? '') !== 'active') {
            throw ApiException::unauthorized();
        }
        $permissionsStatement = $connection->prepare('SELECT permission_code FROM voltix.role_permissions
            WHERE role_code = :role ORDER BY permission_code');
        $permissionsStatement->execute(['role' => $current['role_code']]);
        $current['permissions'] = $permissionsStatement->fetchAll(PDO::FETCH_COLUMN);
        Authorization::requireAccess($current, $permissions, $roles);
        if (isset($actor['password_hash'], $actor['updated_at'])
            && !hash_equals(Authorization::version($actor), Authorization::version($current))) {
            throw ApiException::unauthorized();
        }

        return $current;
    }
}
