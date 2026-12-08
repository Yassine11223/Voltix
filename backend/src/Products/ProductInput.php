<?php

declare(strict_types=1);

namespace Voltix\Products;

use Voltix\Http\ApiException;
use Voltix\Modules\ModuleSupport;
use Voltix\Validation\Validator;

final class ProductInput
{
    private const PRODUCT_FIELDS = ['sku', 'name', 'category_id', 'supplier_id', 'price', 'cost',
        'low_stock_threshold', 'description', 'status', 'initial_stock'];

    public static function filters(array $query): array
    {
        Validator::only($query, ['q', 'category_id', 'supplier_id', 'status', 'stock_status', 'page', 'per_page']);
        $filters = [
            'page' => Validator::integer($query['page'] ?? 1, 'page', 1, 1000000),
            'per_page' => Validator::integer($query['per_page'] ?? 25, 'per_page', 1, 100),
        ];
        if (array_key_exists('q', $query)) {
            $filters['q'] = Validator::text($query['q'], 'q', 160, false);
        }
        foreach (['category_id', 'supplier_id'] as $field) {
            if (array_key_exists($field, $query)) {
                $filters[$field] = ModuleSupport::positiveId($query[$field], $field);
            }
        }
        if (array_key_exists('status', $query)) {
            $filters['status'] = Validator::choice($query['status'], 'status', ['active', 'archived']);
        }
        if (array_key_exists('stock_status', $query)) {
            $filters['stock_status'] = Validator::choice($query['stock_status'], 'stock_status', ['out', 'low', 'in-stock']);
        }

        return $filters;
    }

    public static function exportFilters(array $query): array
    {
        if (array_key_exists('page', $query) || array_key_exists('per_page', $query)) {
            throw ApiException::validation(['request' => 'Exports do not accept pagination parameters.']);
        }
        return self::filters($query);
    }

    public static function create(array $input): array
    {
        Validator::only($input, self::PRODUCT_FIELDS);
        if ($input === []) {
            throw ApiException::validation(['request' => 'Submit the required product fields.']);
        }

        $fields = self::metadata($input, true);
        $initialSupplied = array_key_exists('initial_stock', $input);
        $initialStock = Validator::integer(array_key_exists('initial_stock', $input) ? $input['initial_stock'] : 0,
            'initial_stock', 0, 1000000);

        return ['fields' => $fields, 'initial_stock' => $initialStock, 'initial_stock_supplied' => $initialSupplied];
    }

    public static function update(array $input): array
    {
        Validator::only($input, array_diff(self::PRODUCT_FIELDS, ['initial_stock']));
        if ($input === []) {
            throw ApiException::validation(['request' => 'Submit at least one editable product field.']);
        }

        return self::metadata($input, false);
    }

    public static function category(array $input): string
    {
        Validator::only($input, ['name']);
        return Validator::text($input['name'] ?? null, 'name', 80);
    }

    private static function metadata(array $input, bool $create): array
    {
        $fields = [];
        if (array_key_exists('sku', $input) || $create) {
            $fields['sku'] = Validator::text($input['sku'] ?? null, 'sku', 100);
        }
        if (array_key_exists('name', $input) || $create) {
            $fields['name'] = Validator::text($input['name'] ?? null, 'name', 160);
        }
        if (array_key_exists('category_id', $input) || $create) {
            $fields['category_id'] = ModuleSupport::positiveId($input['category_id'] ?? null, 'category_id');
        }
        if (array_key_exists('supplier_id', $input)) {
            $fields['supplier_id'] = ModuleSupport::optionalId($input, 'supplier_id');
        } elseif ($create) {
            $fields['supplier_id'] = null;
        }
        if (array_key_exists('price', $input) || $create) {
            $fields['price'] = ModuleSupport::exactDecimal($input['price'] ?? null, 'price', '1000000000000.00');
            if (ModuleSupport::compareDecimal($fields['price'], '0.00') === 0) {
                throw ApiException::validation(['price' => 'Price must be greater than zero.']);
            }
        }
        if (array_key_exists('cost', $input) || $create) {
            $fields['cost'] = ModuleSupport::exactDecimal(array_key_exists('cost', $input) ? $input['cost'] : '0.00',
                'cost', '1000000000000.00');
        }
        if (array_key_exists('low_stock_threshold', $input) || $create) {
            $threshold = ModuleSupport::integer(array_key_exists('low_stock_threshold', $input) ? $input['low_stock_threshold'] : 5,
                'low_stock_threshold');
            if ($threshold < 0 || $threshold > 2147483647) {
                throw ApiException::validation(['low_stock_threshold' => 'Use an integer from 0 to 2,147,483,647.']);
            }
            $fields['low_stock_threshold'] = $threshold;
        }
        if (array_key_exists('description', $input) || $create) {
            $fields['description'] = Validator::text(array_key_exists('description', $input) ? $input['description'] : '',
                'description', 10000, false);
        }
        if (array_key_exists('status', $input) || $create) {
            $fields['status'] = Validator::choice(array_key_exists('status', $input) ? $input['status'] : 'active',
                'status', ['active', 'archived']);
        }

        return $fields;
    }
}
