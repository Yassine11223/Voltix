<?php

declare(strict_types=1);

namespace Voltix\Users;

use Voltix\Auth\Passwords;
use Voltix\Http\ApiException;
use Voltix\Validation\Validator;

final class EmployeeInput
{
    public static function fields(#[\SensitiveParameter] array $input, bool $create): array
    {
        Validator::only($input, ['employee_code', 'name', 'email', 'password', 'role_code', 'status', 'phone']);
        if ($input === []) {
            throw ApiException::validation(['request' => 'Submit at least one editable field.']);
        }
        $fields = [];
        foreach (['employee_code' => 30, 'name' => 120, 'phone' => 40] as $field => $maximum) {
            if (array_key_exists($field, $input) || ($create && $field !== 'phone')) {
                $fields[$field] = Validator::text($input[$field] ?? null, $field, $maximum, $field !== 'phone');
            }
        }
        if (array_key_exists('email', $input) || $create) {
            $fields['email'] = Validator::email($input['email'] ?? null);
        }
        foreach (['role_code' => ['admin', 'staff'], 'status' => ['active', 'suspended']] as $field => $choices) {
            if (array_key_exists($field, $input) || ($create && $field === 'role_code')) {
                $fields[$field] = Validator::choice($input[$field] ?? null, $field, $choices);
            }
        }
        if (array_key_exists('password', $input) || $create) {
            $fields['password_hash'] = Passwords::hash(Passwords::validate($input['password'] ?? null));
        }
        if ($create) {
            $fields += ['status' => 'active', 'phone' => ''];
        }
        return $fields;
    }

    public static function filters(array $query): array
    {
        Validator::only($query, ['q', 'role_code', 'status', 'page', 'per_page']);
        $result = ['page' => Validator::integer($query['page'] ?? 1, 'page', 1, 1000000),
            'per_page' => Validator::integer($query['per_page'] ?? 25, 'per_page', 1, 100)];
        if (isset($query['q'])) {
            $result['q'] = Validator::text($query['q'], 'q', 120, false);
        }
        foreach (['role_code' => ['admin', 'staff'], 'status' => ['active', 'suspended']] as $field => $choices) {
            if (array_key_exists($field, $query)) {
                $result[$field] = Validator::choice($query[$field], $field, $choices);
            }
        }
        return $result;
    }

    public static function publicUser(array $row): array
    {
        $allowed = ['id', 'employee_code', 'name', 'email', 'role_code', 'status', 'phone', 'last_active_at', 'created_at', 'updated_at'];
        $result = array_intersect_key($row, array_flip($allowed));
        $result['id'] = (string) $row['id'];
        foreach (['last_active_at', 'created_at', 'updated_at'] as $field) {
            if (isset($result[$field])) {
                $result[$field] = (new \DateTimeImmutable($result[$field]))->format('Y-m-d\TH:i:s.uP');
            }
        }
        return $result;
    }
}
