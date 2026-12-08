<?php

declare(strict_types=1);

namespace Voltix\Suppliers;

use PDO;
use Voltix\Modules\ModuleSupport;

final class SupplierRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function list(array $filters): array
    {
        $where = [];
        $parameters = [];
        if (array_key_exists('status', $filters)) {
            $where[] = 'status = :status';
            $parameters['status'] = $filters['status'];
        }
        if (($filters['q'] ?? '') !== '') {
            $where[] = "(supplier_code ILIKE :q_code ESCAPE '!' OR name ILIKE :q_name ESCAPE '!' OR
                contact_person ILIKE :q_contact ESCAPE '!' OR email ILIKE :q_email ESCAPE '!' OR phone ILIKE :q_phone ESCAPE '!')";
            $pattern = ModuleSupport::searchPattern($filters['q']);
            foreach (['q_code', 'q_name', 'q_contact', 'q_email', 'q_phone'] as $field) {
                $parameters[$field] = $pattern;
            }
        }
        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $count = $this->connection->prepare('SELECT count(*) FROM voltix.suppliers' . $clause);
        $count->execute($parameters);
        $statement = $this->connection->prepare('SELECT id, supplier_code, name, contact_person, phone, email, address, status, created_at, updated_at
            FROM voltix.suppliers' . $clause . ' ORDER BY name ASC, id ASC LIMIT :limit OFFSET :offset');
        foreach ($parameters as $name => $value) {
            $statement->bindValue(':' . $name, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', $filters['per_page'], PDO::PARAM_INT);
        $statement->bindValue(':offset', ($filters['page'] - 1) * $filters['per_page'], PDO::PARAM_INT);
        $statement->execute();
        return ['items' => $statement->fetchAll(), 'page' => $filters['page'], 'per_page' => $filters['per_page'], 'total' => (int) $count->fetchColumn()];
    }

    public function find(string $id, bool $lock = false): ?array
    {
        $statement = $this->connection->prepare('SELECT id, supplier_code, name, contact_person, phone, email, address, status, created_at, updated_at
            FROM voltix.suppliers WHERE id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    public function create(array $fields): string
    {
        $statement = $this->connection->prepare('INSERT INTO voltix.suppliers
            (name, contact_person, phone, email, address, status)
            VALUES (:name, :contact_person, :phone, :email, :address, :status) RETURNING id');
        $statement->execute($fields);
        return (string) $statement->fetchColumn();
    }

    public function update(string $id, array $fields): bool
    {
        $assignments = array_map(static fn (string $field): string => $field . ' = :' . $field, array_keys($fields));
        $statement = $this->connection->prepare('UPDATE voltix.suppliers SET ' . implode(', ', $assignments) . ' WHERE id = :id');
        $statement->execute($fields + ['id' => $id]);
        return $statement->rowCount() === 1;
    }

    public function delete(string $id): bool
    {
        $statement = $this->connection->prepare('DELETE FROM voltix.suppliers WHERE id = :id');
        $statement->execute(['id' => $id]);
        return $statement->rowCount() === 1;
    }

    public function candidates(array $request, bool $lock = false): array
    {
        $sql = 'SELECT id, supplier_code, name, contact_person, phone, email, address, status, created_at, updated_at
            FROM voltix.suppliers WHERE voltix.canonical_text(name) = voltix.canonical_text(:company_name)
            OR (email <> :empty_email AND voltix.canonical_text(email) = voltix.canonical_text(:email))
            OR (phone <> :empty_phone AND voltix.canonical_phone(phone) = voltix.canonical_phone(:phone))
            ORDER BY id';
        if ($lock) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->connection->prepare($sql);
        $statement->execute(['company_name' => $request['company_name'], 'email' => $request['email'], 'phone' => $request['phone'],
            'empty_email' => '', 'empty_phone' => '']);
        return $statement->fetchAll();
    }
}
