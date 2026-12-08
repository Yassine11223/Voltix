<?php

declare(strict_types=1);

namespace Voltix\Products;

use PDO;
use Voltix\Auth\ActorGuard;
use Voltix\Auth\Authorization;
use Voltix\Database\Transaction;
use Voltix\Http\ApiException;
use Voltix\Modules\ModuleSupport;

final class ProductService
{
    public function __construct(private readonly PDO $connection, private readonly ProductRepository $products)
    {
    }

    public function list(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['product:read']);
        $filters = ProductInput::filters($query);
        $rows = $this->products->listRows($filters, $actor['role_code'] === 'admin');
        $rows['items'] = array_map(fn (array $row): array => $this->format($row, $actor['role_code'] === 'admin'), $rows['items']);
        return $rows;
    }

    public function export(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['product:read']);
        $filters = ProductInput::exportFilters($query);
        return array_map(fn (array $row): array => $this->format($row, $actor['role_code'] === 'admin'),
            $this->products->exportRows($filters, $actor['role_code'] === 'admin'));
    }

    public function get(array $actor, string $id): array
    {
        Authorization::requireAccess($actor, ['product:read']);
        $id = ModuleSupport::positiveId($id);
        $row = $this->products->find($id, $actor['role_code'] === 'admin');
        if ($row === null) {
            throw new ApiException(404, 'NOT_FOUND', 'Product not found.');
        }
        return $this->format($row, $actor['role_code'] === 'admin');
    }

    public function create(array $actor, array $input): array
    {
        Authorization::requireAccess($actor, ['product:write']);
        $parsed = ProductInput::create($input);
        $this->assertReferences($parsed['fields']);
        $id = Transaction::run($this->connection, function () use ($actor, $parsed): string {
            ActorGuard::require($this->connection, $actor, ['product:write']);
            $id = $this->products->create($parsed['fields']);
            if ($parsed['initial_stock_supplied']) {
                $this->products->insertInitialMovement($id, $parsed['initial_stock'], (string) $actor['id']);
            }
            return $id;
        });

        return $this->get($actor, $id);
    }

    public function update(array $actor, string $id, array $input): array
    {
        Authorization::requireAccess($actor, ['product:write']);
        $id = ModuleSupport::positiveId($id);
        $fields = ProductInput::update($input);
        if ($this->products->find($id, $actor['role_code'] === 'admin') === null) {
            throw new ApiException(404, 'NOT_FOUND', 'Product not found.');
        }
        $this->assertReferences($fields);
        Transaction::run($this->connection, function () use ($actor, $id, $fields): void {
            ActorGuard::require($this->connection, $actor, ['product:write']);
            $this->products->update($id, $fields);
        });

        return $this->get($actor, $id);
    }

    public function delete(array $actor, string $id): array
    {
        Authorization::requireAccess($actor, ['product:delete']);
        $id = ModuleSupport::positiveId($id);
        $deleted = Transaction::run($this->connection, function () use ($actor, $id): bool {
            ActorGuard::require($this->connection, $actor, ['product:delete']);
            return $this->products->delete($id);
        });
        if (!$deleted) {
            throw new ApiException(404, 'NOT_FOUND', 'Product not found.');
        }
        return ['deleted' => true, 'id' => $id];
    }

    public function categories(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['product:read']);
        \Voltix\Validation\Validator::only($query, ['q', 'page', 'per_page']);
        $filters = [
            'page' => \Voltix\Validation\Validator::integer($query['page'] ?? 1, 'page', 1, 1000000),
            'per_page' => \Voltix\Validation\Validator::integer($query['per_page'] ?? 25, 'per_page', 1, 100),
        ];
        if (array_key_exists('q', $query)) {
            $filters['q'] = \Voltix\Validation\Validator::text($query['q'], 'q', 80, false);
        }
        return $this->products->listCategories($filters);
    }

    public function createCategory(array $actor, array $input): array
    {
        Authorization::requireAccess($actor, ['product:write']);
        $name = ProductInput::category($input);
        $id = Transaction::run($this->connection, function () use ($actor, $name): string {
            ActorGuard::require($this->connection, $actor, ['product:write']);
            return $this->products->createCategory($name);
        });
        return ['id' => $id, 'name' => $name];
    }

    public function updateCategory(array $actor, string $id, array $input): array
    {
        Authorization::requireAccess($actor, ['product:write']);
        $id = ModuleSupport::positiveId($id);
        $name = ProductInput::category($input);
        $updated = Transaction::run($this->connection, function () use ($actor, $id, $name): bool {
            ActorGuard::require($this->connection, $actor, ['product:write']);
            return $this->products->updateCategory($id, $name);
        });
        if (!$updated) {
            throw new ApiException(404, 'NOT_FOUND', 'Category not found.');
        }
        return ['id' => $id, 'name' => $name];
    }

    public function deleteCategory(array $actor, string $id): array
    {
        Authorization::requireAccess($actor, ['product:write']);
        $id = ModuleSupport::positiveId($id);
        $deleted = Transaction::run($this->connection, function () use ($actor, $id): bool {
            ActorGuard::require($this->connection, $actor, ['product:write']);
            return $this->products->deleteCategory($id);
        });
        if (!$deleted) {
            throw new ApiException(404, 'NOT_FOUND', 'Category not found.');
        }
        return ['deleted' => true, 'id' => $id];
    }

    public function rowList(array $filters, bool $admin): array
    {
        $rows = $this->products->listRows($filters, $admin);
        $rows['items'] = array_map(fn (array $row): array => $this->format($row, $admin), $rows['items']);
        return $rows;
    }

    public function rowExport(array $filters, bool $admin): array
    {
        return array_map(fn (array $row): array => $this->format($row, $admin), $this->products->exportRows($filters, $admin));
    }

    private function format(array $row, bool $admin): array
    {
        $fields = ['id', 'product_code', 'sku', 'name', 'category_id', 'category_name', 'supplier_id', 'price',
            'low_stock_threshold', 'description', 'status', 'stock', 'stock_status', 'created_at', 'updated_at'];
        if ($admin) {
            $fields = array_merge($fields, ['cost', 'supplier_code', 'supplier_name', 'supplier_contact_person', 'supplier_phone',
                'supplier_email', 'supplier_address', 'supplier_status']);
        }
        $result = ModuleSupport::publicRow($row, $admin, $fields);
        foreach (['low_stock_threshold', 'stock'] as $field) {
            $result[$field] = (int) $result[$field];
        }
        foreach (['price', 'cost'] as $field) {
            if (array_key_exists($field, $result)) {
                $result[$field] = ModuleSupport::money($result[$field]);
            }
        }
        if ($admin && $result['supplier_id'] !== null) {
            $result['supplier'] = [
                'id' => $result['supplier_id'], 'supplier_code' => $result['supplier_code'], 'name' => $result['supplier_name'],
                'contact_person' => $result['supplier_contact_person'], 'phone' => $result['supplier_phone'],
                'email' => $result['supplier_email'], 'address' => $result['supplier_address'], 'status' => $result['supplier_status'],
            ];
        } elseif ($admin) {
            $result['supplier'] = null;
        }
        return $result;
    }

    private function assertReferences(array $fields): void
    {
        if (isset($fields['category_id']) && !$this->products->categoryExists($fields['category_id'])) {
            throw ApiException::validation(['category_id' => 'Category not found.']);
        }
        if (array_key_exists('supplier_id', $fields) && $fields['supplier_id'] !== null
            && !$this->products->supplierExists($fields['supplier_id'])) {
            throw ApiException::validation(['supplier_id' => 'Supplier not found.']);
        }
    }
}
