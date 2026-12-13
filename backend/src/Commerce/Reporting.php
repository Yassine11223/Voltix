<?php

declare(strict_types=1);

namespace Voltix\Commerce;

use PDO;
use Voltix\Auth\Authorization;
use Voltix\Http\ApiException;
use Voltix\Validation\Validator;

final class Reporting
{
    private const COLUMNS = [
        'summary' => ['sales_count', 'gross_sales', 'refunds', 'net_sales', 'average_sale', 'units_sold'],
        'sales-trend' => ['period', 'sales_count', 'gross_sales', 'refunds', 'net_sales'],
        'products' => ['product_id', 'product_name', 'sku', 'units_sold', 'gross_sales', 'refunds', 'net_sales'],
        'cashiers' => ['cashier_id', 'cashier_name', 'sales_count', 'gross_sales', 'refunds', 'net_sales'],
        'inventory' => ['product_id', 'sku', 'name', 'stock', 'cost', 'inventory_value'],
    ];

    private const SUMMARY = <<<'SQL'
        SELECT sales_count, gross_sales, refunds, gross_sales - refunds AS net_sales,
               coalesce(round(gross_sales / nullif(sales_count, 0), 2), 0.00) AS average_sale,
               units_sold
        FROM (
            SELECT (SELECT count(*) FROM period_sales) AS sales_count,
                   (SELECT coalesce(sum(total), 0.00) FROM period_sales) AS gross_sales,
                   (SELECT coalesce(sum(total_refund), 0.00) FROM period_returns) AS refunds,
                   (SELECT coalesce(sum(i.quantity), 0) FROM voltix.sale_items i
                    JOIN period_sales s ON s.id = i.sale_id) AS units_sold
        ) totals
        SQL;

    public function __construct(private readonly PDO $db)
    {
    }

    /** Scope the original sale for both event types, but date each event by its own posting time. */
    private function period(array $actor, array $query, array &$params): string
    {
        $sales = array_merge(["s.state = 'posted'"],
            Queries::dates($query, 's.sold_at', 'sale_date', $params),
            Queries::visibleSales($actor, 's', $params, 'sale_scope'));
        $returns = array_merge(["s.state = 'posted'", "r.state = 'posted'"],
            Queries::dates($query, 'r.returned_at', 'return_date', $params),
            Queries::visibleSales($actor, 's', $params, 'return_scope'));
        $salesWhere = implode(' AND ', $sales);
        $returnsWhere = implode(' AND ', $returns);
        return <<<SQL
            WITH period_sales AS (
                SELECT s.id, s.sold_at, s.cashier_id, s.total, s.subtotal
                FROM voltix.sales s WHERE $salesWhere
            ), period_returns AS (
                SELECT r.id, r.sale_id, r.returned_at, r.total_refund, s.cashier_id
                FROM voltix.returns r JOIN voltix.sales s ON s.id = r.sale_id WHERE $returnsWhere
            )
            SQL;
    }

    public function dashboard(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['dashboard:read']);
        Validator::only($query, ['date_from', 'date_to']);
        $params = [];
        $period = $this->period($actor, $query, $params);
        $summary = self::SUMMARY;
        $admin = $actor['role_code'] === 'admin';
        $cost = $admin ? ', cost' : '';
        $inventoryValue = $admin ? ', coalesce(sum(stock * cost), 0.00)::text AS inventory_value' : '';

        // All dashboard components observe the same statement snapshot during checkouts and returns.
        $sql = <<<SQL
            $period, financial AS ($summary), inventory AS (
                SELECT id, name, sku, category_id, stock, stock_status, low_stock_threshold $cost
                FROM voltix.product_inventory WHERE status = 'active'
            ), stock_totals AS (
                SELECT count(*) AS total_products, coalesce(sum(stock), 0) AS total_units,
                       count(*) FILTER (WHERE stock_status = 'low') AS low_stock_count,
                       count(*) FILTER (WHERE stock_status = 'out') AS out_of_stock_count $inventoryValue
                FROM inventory
            ), categories AS (
                SELECT c.id::text AS category_id, c.name, count(*) AS products, sum(i.stock) AS units $inventoryValue
                FROM inventory i JOIN voltix.categories c ON c.id = i.category_id GROUP BY c.id, c.name
            ), warnings AS (
                SELECT id::text AS product_id, sku, name, stock, low_stock_threshold, stock_status
                FROM inventory WHERE stock_status IN ('out', 'low') ORDER BY stock, id LIMIT 8
            ), recent AS (
                SELECT s.id::text AS id, s.sale_code,
                       to_char(s.sold_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS sold_at,
                       s.cashier_id::text AS cashier_id, s.cashier_name, s.total::text AS total,
                       s.currency_symbol, s.status
                FROM (SELECT id FROM period_sales ORDER BY sold_at DESC, id DESC LIMIT 5) latest
                JOIN voltix.sale_summary s ON s.id = latest.id
            )
            SELECT f.sales_count, f.gross_sales, f.refunds, f.net_sales, f.units_sold, t.*,
                   coalesce((SELECT json_agg(recent ORDER BY sold_at DESC, id::bigint DESC) FROM recent), '[]') AS recent_sales,
                   coalesce((SELECT json_agg(categories ORDER BY name, category_id::bigint) FROM categories), '[]') AS stock_by_category,
                   coalesce((SELECT json_agg(warnings ORDER BY stock, product_id::bigint) FROM warnings), '[]') AS low_stock_products
            FROM financial f CROSS JOIN stock_totals t
            SQL;
        $dashboard = self::format(Queries::rows($this->db, $sql, $params)[0]);
        foreach (['recent_sales', 'stock_by_category', 'low_stock_products'] as $key) {
            $rows = json_decode($dashboard[$key], true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            $dashboard[$key] = array_map(self::format(...), $rows);
        }
        return $dashboard;
    }

    public function report(array $actor, string $type, array $query): array
    {
        Authorization::requireAccess($actor, ['reports:read'], ['admin']);
        [$sql, $params] = $this->select($actor, $type, $query, false);
        if (in_array($type, ['products', 'cashiers', 'inventory'], true)) {
            return Queries::paginated($this->db, $sql, $params, $query, self::format(...));
        }
        $rows = array_map(self::format(...), Queries::rows($this->db, $sql, $params));
        return $type === 'summary' ? $rows[0] : ['items' => $rows];
    }

    /** @return array{columns: list<string>, rows: list<array>} */
    public function export(array $actor, string $type, array $query): array
    {
        Authorization::requireAccess($actor, ['reports:read'], ['admin']);
        [$sql, $params] = $this->select($actor, $type, $query, true);
        $rows = array_map(self::format(...), Queries::exportRows($this->db, $sql, $params));
        return ['columns' => self::COLUMNS[$type], 'rows' => $rows];
    }

    private function select(array $actor, string $type, array $query, bool $export): array
    {
        if (!isset(self::COLUMNS[$type])) {
            throw new ApiException(404, 'NOT_FOUND', 'Report not found.');
        }
        $allowed = $type === 'inventory' ? ['category_id'] : ['date_from', 'date_to'];
        if ($type === 'sales-trend') {
            $allowed[] = 'group_by';
        }
        if (!$export && in_array($type, ['products', 'cashiers', 'inventory'], true)) {
            $allowed = array_merge($allowed, ['page', 'per_page']);
        }
        Validator::only($query, $allowed);
        $params = [];
        if ($type === 'inventory') {
            $category = '';
            if (array_key_exists('category_id', $query)) {
                $params['category_id'] = Validator::id($query['category_id']);
                $category = ' WHERE category_id = :category_id';
            }
            return [<<<SQL
                SELECT id::text AS product_id, sku, name, stock, cost, stock * cost AS inventory_value
                FROM voltix.product_inventory $category ORDER BY sku, id
                SQL, $params];
        }
        $period = $this->period($actor, $query, $params);
        $sql = match ($type) {
            'summary' => $period . "\n" . self::SUMMARY,
            'products' => $period . self::productSales(),
            'cashiers', 'sales-trend' => $period . self::headerSales($type, $query),
        };
        return [$sql, $params];
    }

    private static function headerSales(string $type, array $query): string
    {
        $events = <<<'SQL'
            , events AS (
                SELECT sold_at AS event_at, cashier_id, 1 AS sales_count, total AS gross_sales, 0.00 AS refunds
                FROM period_sales
                UNION ALL
                SELECT returned_at, cashier_id, 0, 0.00, total_refund FROM period_returns
            )
            SQL;
        $measures = 'sum(sales_count) AS sales_count, sum(gross_sales) AS gross_sales,
                     sum(refunds) AS refunds, sum(gross_sales) - sum(refunds) AS net_sales';
        if ($type === 'cashiers') {
            return $events . <<<SQL

                SELECT e.cashier_id::text AS cashier_id, u.name AS cashier_name, $measures
                FROM events e JOIN voltix.users u ON u.id = e.cashier_id
                GROUP BY e.cashier_id, u.name ORDER BY gross_sales DESC, e.cashier_id
                SQL;
        }
        $group = Validator::choice($query['group_by'] ?? 'day', 'group_by', ['day', 'month']);
        $format = $group === 'month' ? 'YYYY-MM' : 'YYYY-MM-DD';
        return $events . <<<SQL

            SELECT to_char(event_at AT TIME ZONE 'Africa/Cairo', '$format') AS period, $measures
            FROM events GROUP BY period ORDER BY period
            SQL;
    }

    private static function productSales(): string
    {
        // Allocate each header's paid total across its lines. Differences of cumulative rounded
        // shares reconcile to the paid amount even when several individual shares round up.
        // div(2*n+d, 2*d) rounds the exact positive fraction n/d to the nearest whole cent.
        return <<<'SQL'
            , line_amounts AS (
                SELECT i.product_id, i.quantity, i.line_total, s.total, s.subtotal,
                       sum(i.line_total) OVER (PARTITION BY i.sale_id ORDER BY i.id ROWS UNBOUNDED PRECEDING) AS running_subtotal
                FROM period_sales s JOIN voltix.sale_items i ON i.sale_id = s.id
            ), events AS (
                SELECT product_id, quantity,
                       coalesce((div(200 * total * running_subtotal + subtotal, nullif(2 * subtotal, 0))
                                 - div(200 * total * (running_subtotal - line_total) + subtotal, nullif(2 * subtotal, 0)))
                                 * 0.01, 0.00) AS gross_sales, 0.00 AS refunds
                FROM line_amounts
                UNION ALL
                SELECT i.product_id, 0, 0.00, ri.refund_amount
                FROM period_returns r JOIN voltix.return_items ri ON ri.return_id = r.id
                JOIN voltix.sale_items i ON i.id = ri.sale_item_id
            )
            SELECT e.product_id::text AS product_id, p.name AS product_name, p.sku, sum(quantity) AS units_sold,
                   sum(gross_sales) AS gross_sales, sum(refunds) AS refunds, sum(gross_sales) - sum(refunds) AS net_sales
            FROM events e JOIN voltix.products p ON p.id = e.product_id
            GROUP BY e.product_id, p.name, p.sku ORDER BY gross_sales DESC, e.product_id
            SQL;
    }

    /** Counts and ledger quantities cross the API as safe JSON integers, never numeric strings. */
    private static function format(array $row): array
    {
        foreach (['sales_count', 'units_sold', 'stock', 'low_stock_threshold', 'total_products', 'total_units',
                  'low_stock_count', 'out_of_stock_count', 'products', 'units'] as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = Queries::countInt($row[$column]);
            }
        }
        return $row;
    }
}
