<?php

declare(strict_types=1);

namespace Voltix\Settings;

use Voltix\Modules\ModuleSupport;
use Voltix\Validation\Validator;

final class SettingsInput
{
    private const FIELDS = ['store_name', 'store_branch', 'store_phone', 'store_email', 'store_address', 'store_tax_id',
        'currency_symbol', 'tax_rate', 'receipt_header', 'receipt_footer', 'auto_print', 'scan_sound',
        'low_stock_threshold', 'prevent_negative_stock', 'auto_deduct_stock'];

    public static function fields(array $input): array
    {
        Validator::only($input, self::FIELDS);
        if ($input === []) {
            throw \Voltix\Http\ApiException::validation(['request' => 'Submit at least one editable setting.']);
        }
        $fields = [];
        foreach (['store_name' => 160, 'currency_symbol' => 10] as $field => $maximum) {
            if (array_key_exists($field, $input)) {
                $fields[$field] = Validator::text($input[$field], $field, $maximum);
            }
        }
        foreach (['store_branch' => 160, 'store_phone' => 40, 'store_address' => 500, 'store_tax_id' => 80,
            'receipt_header' => 500, 'receipt_footer' => 1000] as $field => $maximum) {
            if (array_key_exists($field, $input)) {
                $fields[$field] = Validator::text($input[$field], $field, $maximum, false);
            }
        }
        if (array_key_exists('store_email', $input)) {
            $fields['store_email'] = is_string($input['store_email']) && trim($input['store_email']) === ''
                ? '' : Validator::email($input['store_email']);
        }
        if (array_key_exists('tax_rate', $input)) {
            $fields['tax_rate'] = ModuleSupport::exactDecimal($input['tax_rate'], 'tax_rate', '100.00');
        }
        foreach (['auto_print', 'scan_sound', 'prevent_negative_stock', 'auto_deduct_stock'] as $field) {
            if (array_key_exists($field, $input)) {
                $fields[$field] = Validator::boolean($input[$field], $field);
            }
        }
        if (array_key_exists('low_stock_threshold', $input)) {
            $threshold = ModuleSupport::integer($input['low_stock_threshold'], 'low_stock_threshold');
            if ($threshold < 1 || $threshold > 2147483647) {
                throw \Voltix\Http\ApiException::validation(['low_stock_threshold' => 'Use an integer from 1 to 2,147,483,647.']);
            }
            $fields['low_stock_threshold'] = $threshold;
        }
        return $fields;
    }
}
