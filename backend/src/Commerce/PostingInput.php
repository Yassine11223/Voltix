<?php

declare(strict_types=1);

namespace Voltix\Commerce;

use Voltix\Http\ApiException;
use Voltix\Validation\Validator;

final class PostingInput
{
    public static function checkout(array $input): array
    {
        Validator::only($input, ['items', 'payment_method', 'amount_tendered', 'discount_type',
            'discount_value', 'customer_name', 'note']);
        $input += ['discount_type' => 'none', 'discount_value' => '0.00', 'customer_name' => '', 'note' => ''];
        $method = Validator::choice($input['payment_method'] ?? null, 'payment_method', ['cash', 'card']);
        if ($method === 'card' && array_key_exists('amount_tendered', $input)) {
            throw ApiException::validation(['amount_tendered' => 'Omit tender for a card payment.']);
        }
        $discount = Validator::choice($input['discount_type'], 'discount_type', ['none', 'percent', 'fixed']);
        $maximum = match ($discount) {
            'none' => '0.00',
            'percent' => '100.00',
            'fixed' => '1000000000000.00',
        };
        return [
            'items' => self::items($input['items'] ?? null, false),
            'payment_method' => $method,
            'amount_tendered' => $method === 'cash'
                ? Validator::decimal($input['amount_tendered'] ?? null, 'amount_tendered') : '0.00',
            'discount_type' => $discount,
            'discount_value' => Validator::decimal($input['discount_value'], 'discount_value', $maximum),
            'customer_name' => Validator::text($input['customer_name'], 'customer_name', 200, false),
            'note' => Validator::text($input['note'], 'note', 1000, false),
        ];
    }

    public static function refund(array $input): array
    {
        Validator::only($input, ['sale_id', 'refund_method', 'override_return_window', 'note', 'items']);
        $input += ['override_return_window' => false, 'note' => ''];
        return [
            'sale_id' => Validator::id($input['sale_id'] ?? null),
            'refund_method' => Validator::choice($input['refund_method'] ?? null, 'refund_method', ['cash', 'card']),
            'override_return_window' => Validator::boolean($input['override_return_window'], 'override_return_window'),
            'note' => Validator::text($input['note'], 'note', 1000, false),
            'items' => self::items($input['items'] ?? null, true),
        ];
    }

    private static function items(mixed $items, bool $return): array
    {
        $lines = Validator::items($items, 'items');
        $idField = $return ? 'sale_item_id' : 'product_id';
        $allowed = $return ? [$idField, 'quantity', 'reason', 'restock'] : [$idField, 'quantity'];
        $seen = [];
        foreach ($lines as $line) {
            if (!is_array($line) || array_is_list($line)) {
                throw ApiException::validation(['items' => 'Each item must be a JSON object.']);
            }
            Validator::only($line, $allowed);
            $id = Validator::id($line[$idField] ?? null);
            if (isset($seen[$id])) {
                throw ApiException::validation(['items' => 'Include each item only once.']);
            }
            $seen[$id] = true;
            // Validator::integer also accepts query strings; JSON document quantities must be integers.
            if (!is_int($line['quantity'] ?? null)) {
                throw ApiException::validation(['quantity' => 'Use a JSON integer.']);
            }
            Validator::integer($line['quantity'], 'quantity', 1, 1000000);
            if ($return) {
                Validator::choice($line['reason'] ?? null, 'reason',
                    ['Defective', 'Wrong item', 'Customer changed mind', 'Damaged in store', 'Other']);
                Validator::boolean($line['restock'] ?? null, 'restock');
            }
        }
        return $lines;
    }
}
