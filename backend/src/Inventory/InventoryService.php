<?php

declare(strict_types=1);

namespace Voltix\Inventory;

use PDO;
use Voltix\Auth\ActorGuard;
use Voltix\Auth\Authorization;
use Voltix\Database\Transaction;
use Voltix\Http\ApiException;
use Voltix\Modules\ModuleSupport;
use Voltix\Products\ProductService;

final class InventoryService
{
    public function __construct(private readonly PDO $connection, private readonly ProductService $products)
    {
    }

    public function list(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['inventory:read']);
        return $this->products->rowList(InventoryInput::products($query), $actor['role_code'] === 'admin');
    }

    public function export(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['inventory:read']);
        return $this->products->rowExport(InventoryInput::productExport($query), $actor['role_code'] === 'admin');
    }

    public function summary(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['inventory:read']);
        \Voltix\Validation\Validator::only($query, ['category_id']);
        $category = null;
        if (array_key_exists('category_id', $query)) {
            $category = ModuleSupport::positiveId($query['category_id'], 'category_id');
        }
        $where = "pi.status = 'active'";
        $parameters = [];
        if ($category !== null) {
            $where .= ' AND pi.category_id = :category_id';
            $parameters['category_id'] = $category;
        }
        $statement = $this->connection->prepare("SELECT count(*) AS total_products,
                coalesce(sum(pi.stock), 0) AS total_units,
                count(*) FILTER (WHERE pi.stock_status = 'low') AS low_stock_count,
                count(*) FILTER (WHERE pi.stock_status = 'out') AS out_of_stock_count,
                coalesce(sum(pi.stock * pi.cost), 0)::numeric(30,2) AS inventory_value
            FROM voltix.product_inventory pi WHERE $where");
        $statement->execute($parameters);
        $totals = $statement->fetch();
        $statement = $this->connection->prepare("SELECT pi.category_id, c.name,
                count(*) AS products, coalesce(sum(pi.stock), 0) AS units,
                coalesce(sum(pi.stock * pi.cost), 0)::numeric(30,2) AS inventory_value
            FROM voltix.product_inventory pi JOIN voltix.categories c ON c.id = pi.category_id
            WHERE $where GROUP BY pi.category_id, c.name ORDER BY c.name ASC, pi.category_id ASC");
        $statement->execute($parameters);
        $byCategory = [];
        foreach ($statement->fetchAll() as $row) {
            $item = ['category_id' => (string) $row['category_id'], 'name' => $row['name'],
                'products' => (int) $row['products'], 'units' => (int) $row['units']];
            if ($actor['role_code'] === 'admin') {
                $item['inventory_value'] = $this->money($row['inventory_value']);
            }
            $byCategory[] = $item;
        }
        $result = [
            'total_products' => (int) $totals['total_products'],
            'total_units' => (int) $totals['total_units'],
            'low_stock_count' => (int) $totals['low_stock_count'],
            'out_of_stock_count' => (int) $totals['out_of_stock_count'],
            'by_category' => $byCategory,
        ];
        if ($actor['role_code'] === 'admin') {
            $result['inventory_value'] = $this->money($totals['inventory_value']);
        }
        return $result;
    }

    public function movements(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['movement:read']);
        $filters = InventoryInput::movements($query);
        [$where, $parameters] = $this->movementWhere($filters);
        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $count = $this->connection->prepare('SELECT count(*) FROM voltix.stock_movements m' . $clause);
        $count->execute($parameters);
        $statement = $this->connection->prepare('SELECT m.id, m.product_id, m.movement_type, m.quantity_change,
                m.stock_before, m.stock_after, m.reason, m.reference, m.actor_id, m.actor_name,
                m.product_name, m.sku, m.occurred_at, m.recorded_at, m.sale_item_id, m.receipt_item_id, m.return_item_id
            FROM voltix.stock_movements m' . $clause . ' ORDER BY m.recorded_at DESC, m.id DESC LIMIT :limit OFFSET :offset');
        $this->bind($statement, $parameters);
        $statement->bindValue(':limit', $filters['per_page'], PDO::PARAM_INT);
        $statement->bindValue(':offset', ($filters['page'] - 1) * $filters['per_page'], PDO::PARAM_INT);
        $statement->execute();
        $items = array_map($this->formatMovement(...), $statement->fetchAll());
        return ['items' => $items, 'page' => $filters['page'], 'per_page' => $filters['per_page'], 'total' => (int) $count->fetchColumn()];
    }

    public function movementExport(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['movement:read']);
        [$where, $parameters] = $this->movementWhere(InventoryInput::movementExport($query));
        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $statement = $this->connection->prepare('SELECT m.id, m.product_id, m.movement_type, m.quantity_change,
                m.stock_before, m.stock_after, m.reason, m.reference, m.actor_id, m.actor_name,
                m.product_name, m.sku, m.occurred_at, m.recorded_at, m.sale_item_id, m.receipt_item_id, m.return_item_id
            FROM voltix.stock_movements m' . $clause . ' ORDER BY m.recorded_at DESC, m.id DESC LIMIT 10000');
        $statement->execute($parameters);
        return array_map($this->formatMovement(...), $statement->fetchAll());
    }

    public function initial(array $actor, array $input): array
    {
        Authorization::requireAccess($actor, ['inventory:write']);
        $fields = InventoryInput::initial($input);
        $movement = Transaction::run($this->connection, function () use ($actor, $fields): array {
            ActorGuard::require($this->connection, $actor, ['inventory:write']);
            $product = $this->lockProduct($fields['product_id']);
            if ($product === null) {
                throw new ApiException(404, 'NOT_FOUND', 'Product not found.');
            }
            if ($this->hasMovement($fields['product_id'])) {
                throw new ApiException(409, 'CONSTRAINT_VIOLATION', 'Initial stock must be the product\'s first movement.');
            }
            $id = $this->insertMovement($fields['product_id'], 'initial', $fields['quantity'], $fields['reason'], $fields['reference'], (string) $actor['id']);
            return $this->movementById($id);
        });
        return ['movement' => $this->formatMovement($movement), 'stock' => (int) $movement['stock_after']];
    }

    public function adjust(array $actor, array $input): array
    {
        Authorization::requireAccess($actor, ['inventory:write']);
        $fields = InventoryInput::adjustment($input);
        $movement = Transaction::run($this->connection, function () use ($actor, $fields): array {
            ActorGuard::require($this->connection, $actor, ['inventory:write']);
            $product = $this->lockProduct($fields['product_id']);
            if ($product === null) {
                throw new ApiException(404, 'NOT_FOUND', 'Product not found.');
            }
            $stock = $this->currentStock($fields['product_id']);
            if ($fields['quantity_change'] < 0 && $stock + $fields['quantity_change'] < 0) {
                throw new ApiException(409, 'INSUFFICIENT_STOCK', 'The adjustment would make stock negative.');
            }
            $id = $this->insertMovement($fields['product_id'], 'adjust', $fields['quantity_change'], $fields['reason'], $fields['reference'], (string) $actor['id']);
            return $this->movementById($id);
        });
        return ['movement' => $this->formatMovement($movement), 'stock' => (int) $movement['stock_after']];
    }

    public function receipts(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['inventory:write']);
        $filters = InventoryInput::receipts($query);
        [$where, $parameters] = $this->receiptWhere($filters);
        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $count = $this->connection->prepare('SELECT count(*) FROM voltix.stock_receipts r' . $clause);
        $count->execute($parameters);
        $statement = $this->connection->prepare('SELECT r.id, r.receipt_code, r.state, r.supplier_id,
                r.received_by_id, r.received_at, r.delivery_reference
            FROM voltix.stock_receipts r' . $clause . ' ORDER BY r.received_at DESC, r.id DESC LIMIT :limit OFFSET :offset');
        $this->bind($statement, $parameters);
        $statement->bindValue(':limit', $filters['per_page'], PDO::PARAM_INT);
        $statement->bindValue(':offset', ($filters['page'] - 1) * $filters['per_page'], PDO::PARAM_INT);
        $statement->execute();
        return ['items' => array_map($this->formatReceiptHeader(...), $statement->fetchAll()), 'page' => $filters['page'],
            'per_page' => $filters['per_page'], 'total' => (int) $count->fetchColumn()];
    }

    public function receipt(array $actor, string $id): array
    {
        Authorization::requireAccess($actor, ['inventory:write']);
        $id = ModuleSupport::positiveId($id);
        $receipt = $this->receiptById($id);
        if ($receipt === null) {
            throw new ApiException(404, 'NOT_FOUND', 'Stock receipt not found.');
        }
        return $this->formatReceipt($receipt);
    }

    public function receive(array $actor, array $input): array
    {
        Authorization::requireAccess($actor, ['inventory:write']);
        $fields = InventoryInput::receipt($input);
        $id = Transaction::run($this->connection, function () use ($actor, $fields): string {
            ActorGuard::require($this->connection, $actor, ['inventory:write']);
            if (!$this->exists('SELECT 1 FROM voltix.suppliers WHERE id = :id', ['id' => $fields['supplier_id']])) {
                throw new ApiException(422, 'VALIDATION_ERROR', 'Check the submitted fields.', ['supplier_id' => 'Supplier not found.']);
            }
            $this->lockReceiptProducts($fields['items']);
            $statement = $this->connection->prepare('INSERT INTO voltix.stock_receipts
                (supplier_id, received_by_id, delivery_reference) VALUES (:supplier_id, :received_by_id, :delivery_reference) RETURNING id');
            $statement->execute(['supplier_id' => $fields['supplier_id'], 'received_by_id' => (string) $actor['id'],
                'delivery_reference' => $fields['delivery_reference']]);
            $id = (string) $statement->fetchColumn();
            $line = $this->connection->prepare('INSERT INTO voltix.stock_receipt_items(receipt_id, product_id, quantity)
                VALUES (:receipt_id, :product_id, :quantity)');
            foreach ($fields['items'] as $item) {
                $line->execute(['receipt_id' => $id, 'product_id' => $item['product_id'], 'quantity' => $item['quantity']]);
            }
            $post = $this->connection->prepare("UPDATE voltix.stock_receipts SET state = 'posted' WHERE id = :id");
            $post->execute(['id' => $id]);
            return $id;
        });

        return $this->receipt($actor, $id);
    }

    private function lockProduct(string $id): ?array
    {
        $statement = $this->connection->prepare('SELECT id FROM voltix.products WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    private function lockReceiptProducts(array $items): void
    {
        $ids = array_values(array_unique(array_column($items, 'product_id')));
        usort($ids, static function (string $left, string $right): int {
            return (strlen($left) <=> strlen($right)) ?: (strcmp($left, $right) <=> 0);
        });
        $placeholders = [];
        $parameters = [];
        foreach ($ids as $index => $id) {
            $name = 'product_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $id;
        }
        $statement = $this->connection->prepare('SELECT id, status FROM voltix.products WHERE id IN (' . implode(',', $placeholders) . ') ORDER BY id FOR UPDATE');
        $statement->execute($parameters);
        $rows = $statement->fetchAll();
        if (count($rows) !== count($ids)) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Check the submitted fields.', ['items' => 'Every receipt product must exist.']);
        }
        foreach ($rows as $row) {
            if ($row['status'] !== 'active') {
                throw new ApiException(422, 'VALIDATION_ERROR', 'Check the submitted fields.', ['items' => 'Only active products can be received.']);
            }
        }
    }

    private function insertMovement(string $productId, string $type, int $quantity, string $reason, string $reference, string $actorId): string
    {
        $statement = $this->connection->prepare('INSERT INTO voltix.stock_movements
            (product_id, movement_type, quantity_change, reason, reference, actor_id)
            VALUES (:product_id, :movement_type, :quantity, :reason, :reference, :actor_id) RETURNING id');
        $statement->execute(['product_id' => $productId, 'movement_type' => $type, 'quantity' => $quantity,
            'reason' => $reason, 'reference' => $reference, 'actor_id' => $actorId]);
        return (string) $statement->fetchColumn();
    }

    private function movementById(string $id): array
    {
        $statement = $this->connection->prepare('SELECT id, product_id, movement_type, quantity_change, stock_before, stock_after,
                reason, reference, actor_id, actor_name, product_name, sku, occurred_at, recorded_at,
                sale_item_id, receipt_item_id, return_item_id FROM voltix.stock_movements WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        if ($row === false) {
            throw new ApiException(500, 'INTERNAL_ERROR', 'An internal server error occurred.');
        }
        return $row;
    }

    private function formatMovement(array $row): array
    {
        $result = ModuleSupport::publicRow($row, true, ['id', 'product_id', 'movement_type', 'quantity_change', 'stock_before', 'stock_after',
            'reason', 'reference', 'actor_id', 'actor_name', 'product_name', 'sku', 'occurred_at', 'recorded_at',
            'sale_item_id', 'receipt_item_id', 'return_item_id']);
        foreach (['quantity_change', 'stock_before', 'stock_after'] as $field) {
            $result[$field] = (int) $result[$field];
        }
        return $result;
    }

    private function receiptById(string $id): ?array
    {
        $statement = $this->connection->prepare('SELECT id, receipt_code, state, supplier_id, received_by_id, received_at, delivery_reference
            FROM voltix.stock_receipts WHERE id = :id');
        $statement->execute(['id' => $id]);
        $header = $statement->fetch();
        if ($header === false) {
            return null;
        }
        $items = $this->connection->prepare('SELECT id, product_id, quantity FROM voltix.stock_receipt_items WHERE receipt_id = :id ORDER BY id');
        $items->execute(['id' => $id]);
        $header['items'] = array_map(static fn (array $item): array => ['id' => (string) $item['id'],
            'product_id' => (string) $item['product_id'], 'quantity' => (int) $item['quantity']], $items->fetchAll());
        return $header;
    }

    private function formatReceiptHeader(array $row): array
    {
        return ModuleSupport::publicRow($row, true, ['id', 'receipt_code', 'state', 'supplier_id', 'received_by_id', 'received_at', 'delivery_reference']);
    }

    private function formatReceipt(array $row): array
    {
        $result = $this->formatReceiptHeader($row);
        $result['items'] = $row['items'];
        return $result;
    }

    private function movementWhere(array $filters): array
    {
        $where = [];
        $parameters = [];
        foreach (['product_id', 'movement_type', 'actor_id'] as $field) {
            if (array_key_exists($field, $filters)) {
                $where[] = 'm.' . $field . ' = :' . $field;
                $parameters[$field] = $filters[$field];
            }
        }
        if (isset($filters['date_from'])) {
            $where[] = "m.occurred_at >= (CAST(:date_from AS date) AT TIME ZONE 'Africa/Cairo')";
            $parameters['date_from'] = $filters['date_from'];
        }
        if (isset($filters['date_to'])) {
            $where[] = "m.occurred_at < ((CAST(:date_to AS date) + INTERVAL '1 day') AT TIME ZONE 'Africa/Cairo')";
            $parameters['date_to'] = $filters['date_to'];
        }
        return [$where, $parameters];
    }

    private function receiptWhere(array $filters): array
    {
        $where = [];
        $parameters = [];
        if (isset($filters['supplier_id'])) {
            $where[] = 'r.supplier_id = :supplier_id';
            $parameters['supplier_id'] = $filters['supplier_id'];
        }
        if (isset($filters['date_from'])) {
            $where[] = "r.received_at >= (CAST(:date_from AS date) AT TIME ZONE 'Africa/Cairo')";
            $parameters['date_from'] = $filters['date_from'];
        }
        if (isset($filters['date_to'])) {
            $where[] = "r.received_at < ((CAST(:date_to AS date) + INTERVAL '1 day') AT TIME ZONE 'Africa/Cairo')";
            $parameters['date_to'] = $filters['date_to'];
        }
        return [$where, $parameters];
    }

    private function currentStock(string $productId): int
    {
        $statement = $this->connection->prepare('SELECT coalesce(sum(quantity_change), 0) FROM voltix.stock_movements WHERE product_id = :id');
        $statement->execute(['id' => $productId]);
        return (int) $statement->fetchColumn();
    }

    private function hasMovement(string $productId): bool
    {
        $statement = $this->connection->prepare('SELECT 1 FROM voltix.stock_movements WHERE product_id = :id LIMIT 1');
        $statement->execute(['id' => $productId]);
        return $statement->fetchColumn() !== false;
    }

    private function exists(string $sql, array $parameters): bool
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchColumn() !== false;
    }

    private function bind(\PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $name => $value) {
            $statement->bindValue(':' . $name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
    }

    private function money(mixed $value): string
    {
        return ModuleSupport::money($value);
    }
}
