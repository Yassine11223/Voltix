<?php

declare(strict_types=1);

namespace Voltix\Users;

use Closure;

interface UserRepository
{
    public function transaction(Closure $operation): mixed;
    public function lockAdministration(): void;
    public function findByEmail(string $email, bool $lock = false): ?array;
    public function findById(string $id, bool $lock = false): ?array;
    public function permissions(string $role): array;
    public function list(array $filters): array;
    public function create(array $fields): array;
    public function update(string $id, array $fields): array;
    public function recordLogin(string $id, ?string $rehash): array;
    public function activeAdminCount(): int;
}
