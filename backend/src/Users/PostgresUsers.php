<?php

declare(strict_types=1);

namespace Voltix\Users;

use Closure;
use LogicException;
use PDO;
use Voltix\Database\Transaction;

final class PostgresUsers implements UserRepository
{
    private const COLUMNS = 'id, employee_code, name, email, password_hash, role_code, status, phone, last_active_at, created_at, updated_at';

    public function __construct(private readonly PDO $connection)
    {
    }

    public function transaction(Closure $operation): mixed
    {
        return Transaction::run($this->connection, static fn () => $operation());
    }

    public function lockAdministration(): void
    {
        // Same lock as the last-active-Admin trigger, always before user row locks.
        $this->connection->query('SELECT pg_catalog.pg_advisory_xact_lock(8611, 1)');
    }

    public function findByEmail(string $email, bool $lock = false): ?array
    {
        return $this->one('SELECT ' . self::COLUMNS . ' FROM voltix.users WHERE lower(email) = lower(:email)' . ($lock ? ' FOR UPDATE' : ''), ['email' => $email]);
    }

    public function findById(string $id, bool $lock = false): ?array
    {
        return $this->one('SELECT ' . self::COLUMNS . ' FROM voltix.users WHERE id = :id' . ($lock ? ' FOR UPDATE' : ''), ['id' => $id]);
    }

    public function permissions(string $role): array
    {
        $statement = $this->connection->prepare('SELECT permission_code FROM voltix.role_permissions WHERE role_code = :role ORDER BY permission_code');
        $statement->execute(['role' => $role]);
        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    public function list(array $filters): array
    {
        $where = [];
        $parameters = [];
        foreach (['role_code', 'status'] as $field) {
            if (isset($filters[$field])) {
                $where[] = $field . ' = :' . $field;
                $parameters[$field] = $filters[$field];
            }
        }
        if (($filters['q'] ?? '') !== '') {
            $where[] = "(name ILIKE :q_name ESCAPE '!' OR email ILIKE :q_email ESCAPE '!' OR employee_code ILIKE :q_code ESCAPE '!')";
            $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']) . '%';
            foreach (['q_name', 'q_email', 'q_code'] as $field) {
                $parameters[$field] = $pattern;
            }
        }
        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $count = $this->one('SELECT count(*) AS total FROM voltix.users' . $clause, $parameters);
        $statement = $this->connection->prepare('SELECT ' . self::COLUMNS . ' FROM voltix.users' . $clause
            . ' ORDER BY id ASC LIMIT :limit OFFSET :offset');
        foreach ($parameters as $name => $value) {
            $statement->bindValue(':' . $name, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', $filters['per_page'], PDO::PARAM_INT);
        $statement->bindValue(':offset', ($filters['page'] - 1) * $filters['per_page'], PDO::PARAM_INT);
        $statement->execute();
        return ['items' => $statement->fetchAll(), 'page' => $filters['page'], 'per_page' => $filters['per_page'], 'total' => (int) $count['total']];
    }

    public function create(array $fields): array
    {
        return $this->one('INSERT INTO voltix.users (employee_code, name, email, password_hash, role_code, status, phone)
            VALUES (:employee_code, :name, :email, :password_hash, :role_code, :status, :phone) RETURNING ' . self::COLUMNS, $fields);
    }

    public function update(string $id, array $fields): array
    {
        $allowed = ['employee_code', 'name', 'email', 'password_hash', 'role_code', 'status', 'phone'];
        if ($fields === [] || array_diff(array_keys($fields), $allowed) !== []) {
            throw new LogicException('Invalid repository update fields.');
        }
        $assignments = array_map(static fn (string $field): string => $field . ' = :' . $field, array_keys($fields));
        return $this->one('UPDATE voltix.users SET ' . implode(', ', $assignments) . ' WHERE id = :id RETURNING ' . self::COLUMNS,
            $fields + ['id' => $id]);
    }

    public function recordLogin(string $id, ?string $rehash): array
    {
        $fields = ['id' => $id];
        $password = '';
        if ($rehash !== null) {
            $password = ', password_hash = :password_hash';
            $fields['password_hash'] = $rehash;
        }
        return $this->one('UPDATE voltix.users SET last_active_at = clock_timestamp()' . $password . ' WHERE id = :id RETURNING ' . self::COLUMNS, $fields);
    }

    public function activeAdminCount(): int
    {
        return (int) $this->connection->query("SELECT count(*) FROM voltix.users WHERE role_code = 'admin' AND status = 'active'")->fetchColumn();
    }

    private function one(string $sql, array $parameters): ?array
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }
}
