<?php

declare(strict_types=1);

namespace Voltix\Commerce;

use Closure;
use PDO;
use Voltix\Auth\ActorGuard;
use Voltix\Auth\Authorization;
use Voltix\Database\Transaction;
use Voltix\Http\ApiException;

final class Posting
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function checkout(array $actor, array $input, ?Closure $onPosted = null): string|array
    {
        Authorization::requireAccess($actor, ['pos:sell']);
        $header = PostingInput::checkout($input);
        $lines = $header['items'];
        unset($header['items']);
        $items = json_encode($lines, JSON_THROW_ON_ERROR);

        return Transaction::run($this->connection, function (PDO $db) use ($actor, $header, $lines, $items, $onPosted): string|array {
            $cashier = ActorGuard::require($db, $actor, ['pos:sell']);
            // Keep the setting stable through posting. Without a sale movement the same units
            // would remain available to the next checkout even after this transaction commits.
            $deduction = $db->query('SELECT auto_deduct_stock::integer FROM voltix.store_settings WHERE id FOR SHARE')->fetchColumn();
            if ((int) $deduction !== 1) {
                throw new ApiException(409, 'CONSTRAINT_VIOLATION', 'Enable automatic stock deduction before checkout.');
            }

            $this->checkProducts($db, $items, count($lines));
            $insert = $db->prepare('INSERT INTO voltix.sales
                (cashier_id, payment_method, amount_tendered, discount_type, discount_value, customer_name, note)
                VALUES (:cashier_id, :payment_method, :amount_tendered, :discount_type, :discount_value, :customer_name, :note)
                RETURNING id');
            $insert->execute($header + ['cashier_id' => $cashier['id']]);
            $saleId = (string) $insert->fetchColumn();
            $insertLines = $db->prepare('INSERT INTO voltix.sale_items (sale_id, product_id, quantity)
                SELECT :sale_id, i.product_id, i.quantity
                FROM jsonb_populate_recordset(NULL::voltix.sale_items, CAST(:items AS jsonb)) WITH ORDINALITY AS i
                ORDER BY i.ordinality');
            $insertLines->execute(['sale_id' => $saleId, 'items' => $items]);
            $post = $db->prepare("UPDATE voltix.sales SET state = 'posted' WHERE id = :sale_id");
            $post->execute(['sale_id' => $saleId]);
            return $onPosted === null ? $saleId : $onPosted($saleId);
        });
    }

    private function checkProducts(PDO $db, string $items, int $count): void
    {
        // Acquire the same product locks as the movement triggers, before line FK checks.
        // A separate READ COMMITTED statement then sees ledger movements committed while waiting.
        $lock = $db->prepare('SELECT p.id FROM voltix.products p
            JOIN jsonb_populate_recordset(NULL::voltix.sale_items, CAST(:items AS jsonb)) AS i ON i.product_id = p.id
            ORDER BY p.id FOR UPDATE OF p');
        $lock->execute(['items' => $items]);
        if (count($lock->fetchAll(PDO::FETCH_COLUMN)) !== $count) {
            throw new ApiException(409, 'RELATED_RECORD', 'A requested product does not exist.');
        }
        $check = $db->prepare("SELECT count(*) FILTER (WHERE p.status <> 'active') AS archived,
                count(*) FILTER (WHERE i.quantity > p.stock) AS insufficient,
                (sum(p.price * i.quantity) > 1000000000000)::integer AS subtotal_exceeds_limit
            FROM voltix.product_inventory p
            JOIN jsonb_populate_recordset(NULL::voltix.sale_items, CAST(:items AS jsonb)) AS i ON i.product_id = p.id");
        $check->execute(['items' => $items]);
        $result = $check->fetch();
        if ((int) $result['archived'] !== 0) {
            throw new ApiException(409, 'CONSTRAINT_VIOLATION', 'Archived products cannot be sold.');
        }
        if ((int) $result['insufficient'] !== 0) {
            throw new ApiException(409, 'INSUFFICIENT_STOCK', 'There is insufficient stock for this checkout.');
        }
        if ((int) $result['subtotal_exceeds_limit'] !== 0) {
            throw ApiException::validation(['items' => 'The subtotal exceeds the allowed sale amount.']);
        }
    }

    public function refund(array $actor, array $input, ?Closure $onPosted = null, ?string $expectedVersion = null): string|array
    {
        $permission = ($actor['role_code'] ?? '') === 'admin' ? 'returns:process:all' : 'returns:process:own';
        Authorization::requireAccess($actor, [$permission]);
        $header = PostingInput::refund($input);
        $permissions = [$permission];
        if ($header['override_return_window']) {
            Authorization::requireAccess($actor, ['returns:override'], ['admin']);
            $permissions[] = 'returns:override';
        }
        $items = json_encode($header['items'], JSON_THROW_ON_ERROR);
        unset($header['items']);
        // PDO's execute(array) binds values as text, including booleans.
        $header['override_return_window'] = $header['override_return_window'] ? 'true' : 'false';

        return Transaction::run($this->connection, static function (PDO $db) use ($actor, $header, $permissions, $items, $onPosted, $expectedVersion): string|array {
            $processor = ActorGuard::require($db, $actor, $permissions);
            $params = ['sale_id' => $header['sale_id']];
            $where = "id = :sale_id AND state = 'posted'";
            if ($processor['role_code'] === 'staff') {
                $where .= " AND cashier_id = :cashier_id AND sold_at >= CURRENT_TIMESTAMP - INTERVAL '7 days'
                    AND sold_at <= CURRENT_TIMESTAMP";
                $params['cashier_id'] = $processor['id'];
            }
            // Lock before the returns header acquires its FK lock. Posting checks quantities
            // and allocates refunds while every other return against this sale waits.
            $sale = $db->prepare("SELECT id FROM voltix.sales WHERE $where FOR UPDATE");
            $sale->execute($params);
            if ($sale->fetchColumn() === false) {
                throw new ApiException(404, 'NOT_FOUND', 'Sale not found.');
            }
            if ($expectedVersion !== null) {
                if (!preg_match('/^(0|[1-9][0-9]{0,15})$/D', $expectedVersion)) {
                    throw ApiException::validation(['X-Sale-Version' => 'Use the version from the sale detail or receipt.']);
                }
                // Every posted return consumes at least one unit. Checking after the sale lock
                // makes a repeated partial-return request with the same version stale.
                $balance = $db->prepare('SELECT coalesce(sum(returned_quantity), 0)
                    FROM voltix.sale_item_balances WHERE sale_id = :sale_id');
                $balance->execute(['sale_id' => $header['sale_id']]);
                if ($expectedVersion !== (string) $balance->fetchColumn()) {
                    throw new ApiException(409, 'TRANSACTION_CONFLICT', 'The sale has changed. Refresh its returnable quantities.');
                }
            } else {
                // A network replay is indistinguishable from an intentional second matching
                // refund until the cashier supplies a fresh sale version. Restock is excluded
                // because the posting trigger can change that flag when a product is archived.
                $duplicate = $db->prepare("WITH requested AS (
                        SELECT sale_item_id, quantity, reason
                        FROM jsonb_populate_recordset(NULL::voltix.return_items, CAST(:items AS jsonb))
                    )
                    SELECT r.id FROM voltix.returns r JOIN voltix.return_items prior ON prior.return_id = r.id
                    LEFT JOIN requested ON requested.sale_item_id = prior.sale_item_id
                        AND requested.quantity = prior.quantity AND requested.reason = prior.reason
                    WHERE r.state = 'posted' AND r.sale_id = :sale_id AND r.processed_by_id = :processed_by_id
                        AND r.refund_method = :refund_method AND r.note = :note
                        AND r.override_return_window = :override_return_window
                    GROUP BY r.id HAVING count(*) = count(requested.sale_item_id)
                        AND count(*) = (SELECT count(*) FROM requested) LIMIT 1");
                $duplicate->execute($header + ['items' => $items, 'processed_by_id' => $processor['id']]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new ApiException(409, 'TRANSACTION_CONFLICT',
                        'A matching return was already posted. Use the current sale version to confirm another return.');
                }
            }
            $insert = $db->prepare('INSERT INTO voltix.returns
                (sale_id, processed_by_id, refund_method, override_return_window, note)
                VALUES (:sale_id, :processed_by_id, :refund_method, :override_return_window, :note) RETURNING id');
            $insert->execute($header + ['processed_by_id' => $processor['id']]);
            $returnId = (string) $insert->fetchColumn();
            // The posting trigger assigns the final rounding cent in return-item ID order.
            $insertLines = $db->prepare('INSERT INTO voltix.return_items
                (return_id, sale_id, sale_item_id, quantity, reason, restock)
                SELECT :return_id, :sale_id, i.sale_item_id, i.quantity, i.reason, i.restock
                FROM jsonb_populate_recordset(NULL::voltix.return_items, CAST(:items AS jsonb)) WITH ORDINALITY AS i
                ORDER BY i.ordinality');
            $insertLines->execute(['return_id' => $returnId, 'sale_id' => $header['sale_id'], 'items' => $items]);
            $post = $db->prepare("UPDATE voltix.returns SET state = 'posted' WHERE id = :return_id");
            $post->execute(['return_id' => $returnId]);
            return $onPosted === null ? $returnId : $onPosted($returnId);
        });
    }
}
