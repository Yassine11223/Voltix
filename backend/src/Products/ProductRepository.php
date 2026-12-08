<?php

declare(strict_types=1);

namespace Voltix\Products;

use PDO;
use Voltix\Modules\ModuleSupport;

final class ProductRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function listRows(array $filters, bool $admin): array
    {
        [$where, $parameters] = $this->where($filters);
        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $total = (int) $this->one('SELECT count(*) FROM voltix.product_inventory pi
            JOIN voltix.categories c ON c.id = pi.category_id
            LEFT JOIN voltix.suppliers s ON s.id = pi.supplier_id' . $clause, $parameters);
        $sql = 'SELECT ' . $this->select($admin) . ' FROM voltix.product_inventory pi
            JOIN voltix.categories c ON c.id = pi.category_id
            LEFT JOIN voltix.suppliers s ON s.id = pi.supplier_id' . $clause . '
            ORDER BY pi.name ASC, pi.id ASC LIMIT :limit OFFSET :offset';
        $statement = $this->connection->prepare($sql);
        $this->bind($statement, $parameters);
        $statement->bindValue(':limit', $filters['per_page'], PDO::PARAM_INT);
        $statement->bindValue(':offset', ($filters['page'] - 1) * $filters['per_page'], PDO::PARAM_INT);
        $statement->execute();

        return ['items' => $statement->fetchAll(), 'page' => $filters['page'], 'per_page' => $filters['per_page'], 'total' => $total];
    }

    public function exportRows(array $filters, bool $admin): array
    {
        [$where, $parameters] = $this->where($filters);
        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $statement = $this->connection->prepare('SELECT ' . $this->select($admin) . ' FROM voltix.product_inventory pi
            JOIN voltix.categories c ON c.id = pi.category_id
            LEFT JOIN voltix.suppliers s ON s.id = pi.supplier_id' . $clause . '
            ORDER BY pi.name ASC, pi.id ASC LIMIT 10000');
        $statement->execute($parameters);
        return $statement->fetchAll();
    }

    public function find(string $id, bool $admin): ?array
    {
        $statement = $this->connection->prepare('SELECT ' . $this->select($admin) . ' FROM voltix.product_inventory pi
            JOIN voltix.categories c ON c.id = pi.category_id
            LEFT JOIN voltix.suppliers s ON s.id = pi.supplier_id WHERE pi.id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    public function create(array $fields): string
    {
        $statement = $this->connection->prepare('INSERT INTO voltix.products
            (sku, name, category_id, supplier_id, price, cost, low_stock_threshold, description, status)
            VALUES (:sku, :name, :category_id, :supplier_id, :price, :cost, :low_stock_threshold, :description, :status)
            RETURNING id');
        ModuleSupport::execute($statement, $fields);
        return (string) $statement->fetchColumn();
    }

    public function update(string $id, array $fields): void
    {
        $assignments = array_map(static fn (string $field): string => $field . ' = :' . $field, array_keys($fields));
        $statement = $this->connection->prepare('UPDATE voltix.products SET ' . implode(', ', $assignments) . ' WHERE id = :id');
        ModuleSupport::execute($statement, $fields + ['id' => $id]);
    }

    public function delete(string $id): bool
    {
        $statement = $this->connection->prepare('DELETE FROM voltix.products WHERE id = :id');
        $statement->execute(['id' => $id]);
        return $statement->rowCount() === 1;
    }

    public function categoryExists(string $id): bool
    {
        return $this->exists('SELECT 1 FROM voltix.categories WHERE id = :id', ['id' => $id]);
    }

    public function supplierExists(string $id): bool
    {
        return $this->exists('SELECT 1 FROM voltix.suppliers WHERE id = :id', ['id' => $id]);
    }

    public function createCategory(string $name): string
    {
        $statement = $this->connection->prepare('INSERT INTO voltix.categories(name) VALUES (:name) RETURNING id');
        $statement->execute(['name' => $name]);
        return (string) $statement->fetchColumn();
    }

    public function updateCategory(string $id, string $name): bool
    {
        $statement = $this->connection->prepare('UPDATE voltix.categories SET name = :name WHERE id = :id');
        $statement->execute(['name' => $name, 'id' => $id]);
        return $statement->rowCount() === 1;
    }

    public function deleteCategory(string $id): bool
    {
        $statement = $this->connection->prepare('DELETE FROM voltix.categories WHERE id = :id');
        $statement->execute(['id' => $id]);
        return $statement->rowCount() === 1;
    }

    public function findCategory(string $id): ?array
    {
        $statement = $this->connection->prepare('SELECT id, name FROM voltix.categories WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return $row === false ? null : ['id' => (string) $row['id'], 'name' => $row['name']];
    }

    public function listCategories(array $filters): array
    {
        $where = [];
        $parameters = [];
        if (array_key_exists('q', $filters) && $filters['q'] !== '') {
            $where[] = "name ILIKE :q ESCAPE '!'";
            $parameters['q'] = ModuleSupport::searchPattern($filters['q']);
        }
        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $total = (int) $this->one('SELECT count(*) FROM voltix.categories' . $clause, $parameters);
        $statement = $this->connection->prepare('SELECT id, name FROM voltix.categories' . $clause
            . ' ORDER BY name ASC, id ASC LIMIT :limit OFFSET :offset');
        $this->bind($statement, $parameters);
        $statement->bindValue(':limit', $filters['per_page'], PDO::PARAM_INT);
        $statement->bindValue(':offset', ($filters['page'] - 1) * $filters['per_page'], PDO::PARAM_INT);
        $statement->execute();
        $items = array_map(static fn (array $row): array => ['id' => (string) $row['id'], 'name' => $row['name']], $statement->fetchAll());
        return ['items' => $items, 'page' => $filters['page'], 'per_page' => $filters['per_page'], 'total' => $total];
    }

    public function insertInitialMovement(string $productId, int $quantity, string $actorId): string
    {
        $statement = $this->connection->prepare("INSERT INTO voltix.stock_movements
            (product_id, movement_type, quantity_change, reason, actor_id)
            VALUES (:product_id, 'initial', :quantity, 'Opening stock', :actor_id) RETURNING id");
        $statement->execute(['product_id' => $productId, 'quantity' => $quantity, 'actor_id' => $actorId]);
        return (string) $statement->fetchColumn();
    }

    private function select(bool $admin): string
    {
        $fields = 'pi.id, pi.product_code, pi.sku, pi.name, pi.category_id, c.name AS category_name,
            pi.supplier_id, pi.price, pi.low_stock_threshold, pi.description, pi.status, pi.stock, pi.stock_status,
            pi.created_at, pi.updated_at';
        if ($admin) {
            $fields .= ', pi.cost, s.supplier_code, s.name AS supplier_name, s.contact_person AS supplier_contact_person,
                s.phone AS supplier_phone, s.email AS supplier_email, s.address AS supplier_address, s.status AS supplier_status';
        }
        return $fields;
    }

    private function where(array $filters): array
    {
        $where = [];
        $parameters = [];
        foreach (['category_id', 'supplier_id', 'status'] as $field) {
            if (array_key_exists($field, $filters)) {
                $where[] = 'pi.' . $field . ' = :' . $field;
                $parameters[$field] = $filters[$field];
            }
        }
        if (array_key_exists('stock_status', $filters)) {
            $where[] = 'pi.stock_status = :stock_status';
            $parameters['stock_status'] = $filters['stock_status'];
        }
        if (($filters['q'] ?? '') !== '') {
            $where[] = "(pi.product_code ILIKE :q_code ESCAPE '!' OR pi.sku ILIKE :q_sku ESCAPE '!'
                OR pi.name ILIKE :q_name ESCAPE '!' OR c.name ILIKE :q_category ESCAPE '!'
                OR s.name ILIKE :q_supplier ESCAPE '!')";
            $pattern = ModuleSupport::searchPattern($filters['q']);
            foreach (['q_code', 'q_sku', 'q_name', 'q_category', 'q_supplier'] as $field) {
                $parameters[$field] = $pattern;
            }
        }

        return [$where, $parameters];
    }

    private function exists(string $sql, array $parameters): bool
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchColumn() !== false;
    }

    private function one(string $sql, array $parameters): mixed
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchColumn();
    }

    private function bind(\PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $name => $value) {
            $statement->bindValue(':' . $name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
    }
}
