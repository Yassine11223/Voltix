<?php

declare(strict_types=1);

namespace Voltix\Inventory;

use Voltix\Http\ApiException;
use Voltix\Modules\ModuleSupport;
use Voltix\Products\ProductInput;
use Voltix\Validation\Validator;

final class InventoryInput
{
    public static function products(array $query): array
    {
        return ProductInput::filters($query);
    }

    public static function productExport(array $query): array
    {
        return ProductInput::exportFilters($query);
    }

    public static function movements(array $query): array
    {
        Validator::only($query, ['product_id', 'movement_type', 'actor_id', 'date_from', 'date_to', 'page', 'per_page']);
        $filters = [
            'page' => Validator::integer($query['page'] ?? 1, 'page', 1, 1000000),
            'per_page' => Validator::integer($query['per_page'] ?? 25, 'per_page', 1, 100),
        ];
        foreach (['product_id', 'actor_id'] as $field) {
            if (array_key_exists($field, $query)) {
                $filters[$field] = ModuleSupport::positiveId($query[$field], $field);
            }
        }
        if (array_key_exists('movement_type', $query)) {
            $filters['movement_type'] = Validator::choice($query['movement_type'], 'movement_type', ['initial', 'adjust', 'receive', 'sale', 'return']);
        }
        foreach (['date_from', 'date_to'] as $field) {
            if (array_key_exists($field, $query)) {
                $filters[$field] = Validator::date($query[$field], $field);
            }
        }
        if (isset($filters['date_from'], $filters['date_to']) && $filters['date_from'] > $filters['date_to']) {
            throw ApiException::validation(['date_to' => 'The end date must not precede the start date.']);
        }
        return $filters;
    }

    public static function movementExport(array $query): array
    {
        if (array_key_exists('page', $query) || array_key_exists('per_page', $query)) {
            throw ApiException::validation(['request' => 'Exports do not accept pagination parameters.']);
        }
        return self::movements($query);
    }

    public static function receipts(array $query): array
    {
        Validator::only($query, ['supplier_id', 'date_from', 'date_to', 'page', 'per_page']);
        $filters = [
            'page' => Validator::integer($query['page'] ?? 1, 'page', 1, 1000000),
            'per_page' => Validator::integer($query['per_page'] ?? 25, 'per_page', 1, 100),
        ];
        if (array_key_exists('supplier_id', $query)) {
            $filters['supplier_id'] = ModuleSupport::positiveId($query['supplier_id'], 'supplier_id');
        }
        foreach (['date_from', 'date_to'] as $field) {
            if (array_key_exists($field, $query)) {
                $filters[$field] = Validator::date($query[$field], $field);
            }
        }
        if (isset($filters['date_from'], $filters['date_to']) && $filters['date_from'] > $filters['date_to']) {
            throw ApiException::validation(['date_to' => 'The end date must not precede the start date.']);
        }
        return $filters;
    }

    public static function initial(array $input): array
    {
        Validator::only($input, ['product_id', 'quantity', 'reason', 'reference']);
        $quantity = Validator::integer($input['quantity'] ?? null, 'quantity', 0, 1000000);
        return [
            'product_id' => ModuleSupport::positiveId($input['product_id'] ?? null, 'product_id'),
            'quantity' => $quantity,
            'reason' => Validator::text($input['reason'] ?? null, 'reason', 1000),
            'reference' => Validator::text(array_key_exists('reference', $input) ? $input['reference'] : '', 'reference', 200, false),
        ];
    }

    public static function adjustment(array $input): array
    {
        Validator::only($input, ['product_id', 'quantity_change', 'reason', 'reference']);
        $quantity = Validator::integer($input['quantity_change'] ?? null, 'quantity_change', -1000000, 1000000);
        if ($quantity === 0) {
            throw ApiException::validation(['quantity_change' => 'Use a nonzero integer from -1,000,000 to 1,000,000.']);
        }
        return [
            'product_id' => ModuleSupport::positiveId($input['product_id'] ?? null, 'product_id'),
            'quantity_change' => $quantity,
            'reason' => Validator::text($input['reason'] ?? null, 'reason', 1000),
            'reference' => Validator::text(array_key_exists('reference', $input) ? $input['reference'] : '', 'reference', 200, false),
        ];
    }

    public static function receipt(array $input): array
    {
        Validator::only($input, ['supplier_id', 'delivery_reference', 'items']);
        $items = Validator::items($input['items'] ?? null, 'items', 1000);
        $parsed = [];
        $seen = [];
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                throw ApiException::validation(['items' => 'Each receipt item must be an object.']);
            }
            Validator::only($item, ['product_id', 'quantity']);
            $productId = ModuleSupport::positiveId($item['product_id'] ?? null, 'product_id');
            if (isset($seen[$productId])) {
                throw ApiException::validation(['items' => 'A product may appear only once per receipt.']);
            }
            $seen[$productId] = true;
            $quantity = Validator::integer($item['quantity'] ?? null, 'quantity', 1, 1000000);
            $parsed[] = ['product_id' => $productId, 'quantity' => $quantity];
        }
        return [
            'supplier_id' => ModuleSupport::positiveId($input['supplier_id'] ?? null, 'supplier_id'),
            'delivery_reference' => Validator::text(array_key_exists('delivery_reference', $input) ? $input['delivery_reference'] : '',
                'delivery_reference', 200, false),
            'items' => $parsed,
        ];
    }
}
