<?php

declare(strict_types=1);

namespace Voltix\Commerce;

use DateTimeImmutable;
use PDO;
use Voltix\Auth\Authorization;
use Voltix\Http\ApiException;
use Voltix\Validation\Validator;

final class Documents
{
    private const SALE_FIELDS = [
        'id', 'sale_code', 'state', 'sold_at', 'cashier_id', 'cashier_name', 'customer_name', 'note',
        'discount_type', 'discount_value', 'subtotal', 'discount_amount', 'tax_rate', 'tax_amount', 'total',
        'currency_symbol', 'payment_method', 'amount_tendered', 'change_due', 'items_count', 'units_sold',
        'refunded_total', 'net_total', 'status',
    ];
    private const RETURN_FIELDS = [
        'id', 'return_code', 'state', 'sale_id', 'sale_code', 'processed_by_id', 'processed_by_name',
        'returned_at', 'refund_method', 'total_refund', 'override_return_window', 'note', 'currency_symbol',
        'items_count', 'units_returned',
    ];
    private const SALE_FILTERS = ['q', 'date_from', 'date_to', 'payment_method', 'status', 'cashier_id', 'returnable_only'];

    public function __construct(private readonly PDO $db)
    {
    }

    public function sales(array $actor, array $query): array
    {
        self::requireRead($actor, 'sales');
        Validator::only($query, [...self::SALE_FILTERS, 'page', 'per_page']);
        [$sql, $params] = $this->filteredSales($actor, $query);
        return Queries::paginated($this->db, $sql, $params, $query, self::format(...));
    }

    /** @return array{columns: list<string>, rows: list<array>} */
    public function saleExport(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['sales:export'], ['admin']);
        self::requireRead($actor, 'sales');
        Validator::only($query, self::SALE_FILTERS);
        [$sql, $params] = $this->filteredSales($actor, $query);
        $rows = array_map(self::format(...), Queries::exportRows($this->db, $sql, $params));
        return ['columns' => self::SALE_FIELDS, 'rows' => $rows];
    }

    private function filteredSales(array $actor, array $query): array
    {
        $params = [];
        $where = Queries::visibleSales($actor, 's', $params);
        $where = array_merge($where, Queries::dates($query, 's.sold_at', 'sale_date', $params));
        if (array_key_exists('returnable_only', $query)
            && Validator::choice($query['returnable_only'], 'returnable_only', ['true', 'false']) === 'true') {
            $admin = $actor['role_code'] === 'admin';
            Authorization::requireAccess($actor, [$admin ? 'returns:process:all' : 'returns:process:own']);
            $where[] = "s.status <> 'fully_returned'";
            if ($admin) {
                $where[] = "s.sold_at BETWEEN CURRENT_TIMESTAMP - INTERVAL '14 days' AND CURRENT_TIMESTAMP";
            }
        }
        if (array_key_exists('cashier_id', $query)) {
            $params['cashier'] = self::actorFilter($actor, $query['cashier_id']);
            $where[] = 's.cashier_id = :cashier';
        }
        if (array_key_exists('payment_method', $query)) {
            $params['payment'] = Validator::choice($query['payment_method'], 'payment_method', ['cash', 'card']);
            $where[] = 's.payment_method = :payment';
        }
        if (array_key_exists('status', $query)) {
            $params['status'] = Validator::choice($query['status'], 'status',
                ['completed', 'partially_returned', 'fully_returned']);
            $where[] = 's.status = :status';
        }
        if (array_key_exists('q', $query)) {
            $text = Validator::text($query['q'], 'q', 200, false);
            if ($text !== '') {
                $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text) . '%';
                $params += ['q_code' => $pattern, 'q_cashier' => $pattern, 'q_customer' => $pattern];
                $where[] = "(s.sale_code ILIKE :q_code ESCAPE '!' OR s.cashier_name ILIKE :q_cashier ESCAPE '!'
                    OR s.customer_name ILIKE :q_customer ESCAPE '!')";
            }
        }
        return [self::saleQuery($where) . ' ORDER BY s.sold_at DESC, s.id DESC', $params];
    }

    public function sale(array $actor, string $id, bool $receipt = false): array
    {
        self::requireRead($actor, 'sales');
        $params = ['id' => Validator::id($id)];
        $where = ['s.id = :id', ...Queries::visibleSales($actor, 's', $params)];
        return $this->saleDetail($actor, $where, $params, $receipt);
    }

    /** Used by the checkout transaction to capture the authenticated cashier's newly posted document. */
    public function createdSale(array $actor, string $id): array
    {
        Authorization::requireAccess($actor, ['pos:sell']);
        return $this->saleDetail($actor, ['s.id = :id', 's.cashier_id = :actor'],
            ['id' => Validator::id($id), 'actor' => (string) $actor['id']], false);
    }

    private function saleDetail(array $actor, array $where, array $params, bool $receipt): array
    {
        return Queries::snapshot($this->db, function () use ($actor, $where, $params, $receipt): array {
            $sale = $this->one(self::saleQuery($where), $params, 'Sale');
            $lines = Queries::rows($this->db, 'SELECT id, product_id, product_name, sku, unit_price, quantity,
                line_total, returned_quantity, returnable_quantity FROM voltix.sale_item_balances
                WHERE sale_id = :sale_id ORDER BY id', ['sale_id' => $sale['id']]);
            $sale['items'] = array_map(self::format(...), $lines);
            $sale['returns'] = [];
            if (in_array(self::readPermission($actor, 'returns'), $actor['permissions'], true)) {
                $returnParams = ['sale_id' => $sale['id']];
                $visible = ['r.sale_id = :sale_id', ...self::returnScope($actor, $returnParams)];
                $rows = Queries::rows($this->db, self::returnQuery($visible) . ' ORDER BY r.returned_at DESC, r.id DESC', $returnParams);
                $sale['returns'] = array_map(self::format(...), $rows);
            }
            return $receipt ? ['sale' => $sale, 'store' => $this->store()] : ['sale' => $sale];
        });
    }

    public function returns(array $actor, array $query): array
    {
        self::requireRead($actor, 'returns');
        Validator::only($query, ['sale_id', 'date_from', 'date_to', 'processed_by_id', 'page', 'per_page']);
        $params = [];
        $where = self::returnScope($actor, $params);
        $where = array_merge($where, Queries::dates($query, 'r.returned_at', 'return_date', $params));
        if (array_key_exists('sale_id', $query)) {
            $params['sale_id'] = Validator::id($query['sale_id']);
            $where[] = 'r.sale_id = :sale_id';
        }
        if (array_key_exists('processed_by_id', $query)) {
            $params['processor'] = self::actorFilter($actor, $query['processed_by_id']);
            $where[] = 'r.processed_by_id = :processor';
        }
        $sql = self::returnQuery($where) . ' ORDER BY r.returned_at DESC, r.id DESC';
        return Queries::paginated($this->db, $sql, $params, $query, self::format(...));
    }

    public function refund(array $actor, string $id, bool $receipt = false): array
    {
        self::requireRead($actor, 'returns');
        $params = ['id' => Validator::id($id)];
        $where = ['r.id = :id', ...self::returnScope($actor, $params)];
        return Queries::snapshot($this->db, function () use ($where, $params, $receipt): array {
            $refund = $this->returnDetail($where, $params);
            return $receipt ? ['return' => $refund, 'store' => $this->store()] : ['return' => $refund];
        });
    }

    /** Capture the refund and updated sale balance together inside the posting transaction. */
    public function createdRefund(array $actor, string $id): array
    {
        $permission = ($actor['role_code'] ?? '') === 'admin' ? 'returns:process:all' : 'returns:process:own';
        Authorization::requireAccess($actor, [$permission]);
        return Queries::snapshot($this->db, function () use ($actor, $id): array {
            $refund = $this->returnDetail(['r.id = :id', 'r.processed_by_id = :actor'],
                ['id' => Validator::id($id), 'actor' => (string) $actor['id']]);
            $params = ['id' => $refund['sale_id']];
            $visible = ['s.id = :id', ...Queries::visibleSales($actor, 's', $params)];
            $sale = $this->one(self::saleQuery($visible), $params, 'Sale');
            return ['return' => $refund, 'sale' => $sale];
        });
    }

    private function returnDetail(array $where, array $params): array
    {
        $return = $this->one(self::returnQuery($where), $params, 'Return');
        $rows = Queries::rows($this->db, 'SELECT i.id, i.sale_item_id, s.product_name, s.sku, i.quantity,
            i.reason, i.restock, i.refund_amount FROM voltix.return_items i JOIN voltix.sale_items s ON s.id = i.sale_item_id
            WHERE i.return_id = :id ORDER BY i.id', ['id' => $return['id']]);
        $return['items'] = array_map(self::format(...), $rows);
        return $return;
    }

    private function one(string $sql, array $params, string $name): array
    {
        $rows = Queries::rows($this->db, $sql, $params);
        if ($rows === []) {
            throw new ApiException(404, 'NOT_FOUND', $name . ' not found.');
        }
        return self::format($rows[0]);
    }

    private function store(): array
    {
        return self::format(Queries::rows($this->db, 'SELECT store_name, store_branch, store_phone, store_email,
            store_address, store_tax_id, receipt_header, receipt_footer, auto_print FROM voltix.store_settings WHERE id')[0]);
    }

    private static function saleQuery(array $where): string
    {
        return 'SELECT ' . implode(', ', self::SALE_FIELDS) . ' FROM voltix.sale_summary s'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));
    }

    private static function returnQuery(array $where): string
    {
        return 'SELECT ' . implode(', ', self::RETURN_FIELDS) . ' FROM voltix.return_summary r'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));
    }

    private static function readPermission(array $actor, string $resource): string
    {
        return $resource . ':read:' . (($actor['role_code'] ?? '') === 'admin' ? 'all' : 'own');
    }

    private static function requireRead(array $actor, string $resource): void
    {
        Authorization::requireAccess($actor, [self::readPermission($actor, $resource)]);
    }

    private static function actorFilter(array $actor, mixed $value): string
    {
        $id = Validator::id($value);
        if ($actor['role_code'] === 'staff' && $id !== (string) $actor['id']) {
            throw ApiException::forbidden();
        }
        return $id;
    }

    private static function returnScope(array $actor, array &$params): array
    {
        if ($actor['role_code'] === 'admin') {
            return [];
        }
        $params['scope_actor'] = (string) $actor['id'];
        return ['r.processed_by_id = :scope_actor'];
    }

    private static function format(array $row): array
    {
        foreach (['id', 'sale_id', 'sale_item_id', 'product_id', 'cashier_id', 'processed_by_id'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (string) $row[$key];
            }
        }
        foreach (['items_count', 'units_sold', 'units_returned', 'quantity', 'returned_quantity', 'returnable_quantity'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = Queries::countInt($row[$key]);
            }
        }
        foreach (['override_return_window', 'restock', 'auto_print'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = in_array($row[$key], [true, 1, '1', 't', 'true'], true);
            }
        }
        foreach (['sold_at', 'returned_at'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (new DateTimeImmutable($row[$key]))->format('Y-m-d\TH:i:s.uP');
            }
        }
        // sale_summary coalesces an absent refund aggregate to a scale-zero numeric.
        if (isset($row['refunded_total']) && (string) $row['refunded_total'] === '0') {
            $row['refunded_total'] = '0.00';
        }
        return $row;
    }
}
