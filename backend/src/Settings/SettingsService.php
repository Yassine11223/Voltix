<?php

declare(strict_types=1);

namespace Voltix\Settings;

use PDO;
use Voltix\Auth\ActorGuard;
use Voltix\Auth\Authorization;
use Voltix\Database\Transaction;
use Voltix\Http\ApiException;
use Voltix\Modules\ModuleSupport;

final class SettingsService
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function get(array $actor): array
    {
        Authorization::requireAccess($actor, ['pos:sell']);
        return $this->row();
    }

    public function update(array $actor, array $input): array
    {
        Authorization::requireAccess($actor, ['settings:write']);
        $fields = SettingsInput::fields($input);
        Transaction::run($this->connection, function () use ($actor, $fields): void {
            ActorGuard::require($this->connection, $actor, ['settings:write']);
            $assignments = array_map(static fn (string $field): string => $field . ' = :' . $field, array_keys($fields));
            $statement = $this->connection->prepare('UPDATE voltix.store_settings SET ' . implode(', ', $assignments) . ' WHERE id = true');
            ModuleSupport::execute($statement, $fields);
            if ($statement->rowCount() !== 1) {
                throw new ApiException(500, 'INTERNAL_ERROR', 'An internal server error occurred.');
            }
        });
        return $this->get($actor);
    }

    private function row(): array
    {
        $statement = $this->connection->query('SELECT store_name, store_branch, store_phone, store_email, store_address,
            store_tax_id, currency_symbol, tax_rate, receipt_header, receipt_footer, auto_print, scan_sound,
            low_stock_threshold, prevent_negative_stock, auto_deduct_stock, updated_at FROM voltix.store_settings WHERE id = true');
        $row = $statement->fetch();
        if ($row === false) {
            throw new ApiException(500, 'INTERNAL_ERROR', 'An internal server error occurred.');
        }
        $result = ModuleSupport::publicRow($row, true, ['store_name', 'store_branch', 'store_phone', 'store_email', 'store_address',
            'store_tax_id', 'currency_symbol', 'tax_rate', 'receipt_header', 'receipt_footer', 'auto_print', 'scan_sound',
            'low_stock_threshold', 'prevent_negative_stock', 'auto_deduct_stock', 'updated_at']);
        $result['tax_rate'] = $this->money($result['tax_rate']);
        $result['low_stock_threshold'] = (int) $result['low_stock_threshold'];
        foreach (['auto_print', 'scan_sound', 'prevent_negative_stock', 'auto_deduct_stock'] as $field) {
            $result[$field] = $this->boolean($result[$field]);
        }
        return $result;
    }

    private function money(mixed $value): string
    {
        return ModuleSupport::money($value);
    }

    private function boolean(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
