<?php

declare(strict_types=1);

namespace Voltix\Suppliers;

use Voltix\Http\ApiException;
use Voltix\Modules\ModuleSupport;
use Voltix\Validation\Validator;

final class SupplierInput
{
    public static function filters(array $query): array
    {
        Validator::only($query, ['q', 'status', 'page', 'per_page']);
        $filters = [
            'page' => Validator::integer($query['page'] ?? 1, 'page', 1, 1000000),
            'per_page' => Validator::integer($query['per_page'] ?? 25, 'per_page', 1, 100),
        ];
        if (array_key_exists('q', $query)) {
            $filters['q'] = Validator::text($query['q'], 'q', 160, false);
        }
        if (array_key_exists('status', $query)) {
            $filters['status'] = Validator::choice($query['status'], 'status', ['active', 'inactive']);
        }
        return $filters;
    }

    public static function fields(array $input, bool $create): array
    {
        Validator::only($input, ['name', 'contact_person', 'phone', 'email', 'address', 'status']);
        if ($create && !array_key_exists('name', $input)) {
            throw ApiException::validation(['name' => 'This field is required.']);
        }
        if (!$create && $input === []) {
            throw ApiException::validation(['request' => 'Submit at least one editable supplier field.']);
        }
        $fields = [];
        if (array_key_exists('name', $input) || $create) {
            $fields['name'] = Validator::text($input['name'] ?? null, 'name', 120);
        }
        foreach (['contact_person' => 100, 'address' => 500] as $field => $maximum) {
            if (array_key_exists($field, $input) || $create) {
                $fields[$field] = Validator::text(array_key_exists($field, $input) ? $input[$field] : '', $field, $maximum, false);
            }
        }
        if (array_key_exists('phone', $input) || $create) {
            $fields['phone'] = Validator::text(array_key_exists('phone', $input) ? $input['phone'] : '', 'phone', 40, false);
        }
        if (array_key_exists('email', $input) || $create) {
            $fields['email'] = self::emailOrEmpty($input['email'] ?? '', 'email');
        }
        if (array_key_exists('status', $input) || $create) {
            $fields['status'] = Validator::choice(array_key_exists('status', $input) ? $input['status'] : 'active',
                'status', ['active', 'inactive']);
        }
        if ($create) {
            $fields += ['contact_person' => '', 'phone' => '', 'email' => '', 'address' => '', 'status' => 'active'];
        }
        return $fields;
    }

    public static function publicRequest(array $input): array
    {
        $allowed = ['request_type', 'company_name', 'contact_person', 'email', 'phone', 'address', 'notes',
            'product_name', 'category_name', 'quantity', 'offered_unit_price_egp', 'expected_delivery_date'];
        Validator::only($input, $allowed);
        $type = Validator::choice($input['request_type'] ?? null, 'request_type', ['supplier', 'products']);
        $fields = [
            'request_type' => $type,
            'company_name' => Validator::text($input['company_name'] ?? null, 'company_name', 120),
            'contact_person' => Validator::text($input['contact_person'] ?? null, 'contact_person', 100),
            'email' => Validator::email($input['email'] ?? null),
            'phone' => Validator::text($input['phone'] ?? null, 'phone', 30),
            'address' => Validator::text($input['address'] ?? null, 'address', 500),
            'notes' => Validator::text(array_key_exists('notes', $input) ? $input['notes'] : '', 'notes', 2000, false),
        ];
        if (!ModuleSupport::phone($fields['phone'])) {
            throw ApiException::validation(['phone' => 'Enter a valid phone number.']);
        }
        $productFields = ['product_name', 'category_name', 'quantity', 'offered_unit_price_egp', 'expected_delivery_date'];
        if ($type === 'supplier') {
            foreach ($productFields as $field) {
                if (array_key_exists($field, $input)) {
                    throw ApiException::validation([$field => 'This field is only valid for a product offer.']);
                }
            }
            return $fields + ['product_name' => null, 'category_name' => null, 'quantity' => null,
                'offered_unit_price_egp' => null, 'expected_delivery_date' => null];
        }

        $fields['product_name'] = Validator::text($input['product_name'] ?? null, 'product_name', 160);
        $fields['category_name'] = Validator::text($input['category_name'] ?? null, 'category_name', 80);
        $fields['quantity'] = Validator::integer($input['quantity'] ?? null, 'quantity', 1, 1000000);
        $fields['offered_unit_price_egp'] = ModuleSupport::exactDecimal($input['offered_unit_price_egp'] ?? null,
            'offered_unit_price_egp', '1000000000.00');
        if (ModuleSupport::compareDecimal($fields['offered_unit_price_egp'], '0.00') === 0) {
            throw ApiException::validation(['offered_unit_price_egp' => 'The offered price must be greater than zero.']);
        }
        $fields['expected_delivery_date'] = Validator::date($input['expected_delivery_date'] ?? null, 'expected_delivery_date');
        if ($fields['expected_delivery_date'] < ModuleSupport::dateTodayCairo()) {
            throw ApiException::validation(['expected_delivery_date' => 'Choose today or a future date in Cairo.']);
        }
        return $fields;
    }

    public static function review(array $input): array
    {
        Validator::only($input, ['decision', 'supplier_id']);
        $decision = Validator::choice($input['decision'] ?? null, 'decision', ['Approved', 'Rejected']);
        if ($decision === 'Rejected' && array_key_exists('supplier_id', $input)) {
            throw ApiException::validation(['supplier_id' => 'Rejected requests cannot link a supplier.']);
        }
        return ['decision' => $decision, 'supplier_id' => $decision === 'Approved'
            ? ModuleSupport::optionalId($input, 'supplier_id') : null];
    }

    private static function emailOrEmpty(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === '') {
            if (!is_string($value)) {
                throw ApiException::validation([$field => 'Use a valid email address or leave this field empty.']);
            }
            return '';
        }
        return Validator::email($value);
    }
}
