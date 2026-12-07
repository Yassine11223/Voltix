<?php

declare(strict_types=1);

namespace Voltix\Users;

use Voltix\Auth\Passwords;
use Voltix\Http\ApiException;
use Voltix\Validation\Validator;

final class InitialAdmin
{
    public function __construct(private readonly UserRepository $users)
    {
    }

    public function initialize(string $email, string $code, string $name, #[\SensitiveParameter] string $password, bool $reset = false): array
    {
        $email = Validator::email($email);
        Passwords::validate($password);
        // Hash outside the transaction so password work does not hold an administration lock.
        $hash = Passwords::hash($password);
        return $this->users->transaction(function () use ($email, $code, $name, $password, $hash, $reset): array {
            $this->users->lockAdministration();
            $existing = $this->users->findByEmail($email, true);
            if ($existing !== null) {
                if ($existing['role_code'] !== 'admin' || $existing['status'] !== 'active') {
                    throw new ApiException(409, 'ADMIN_SETUP_CONFLICT', 'The selected account must already be an active Admin. Staff accounts cannot be promoted by setup.');
                }
                if (!$reset || password_verify($password, $existing['password_hash'])) {
                    return ['result' => 'unchanged'];
                }
                $this->users->update((string) $existing['id'], ['password_hash' => $hash]);
                return ['result' => 'password_initialized'];
            }
            if ($reset) {
                throw new ApiException(404, 'USER_NOT_FOUND', 'The selected Admin account does not exist.');
            }
            if ($this->users->activeAdminCount() > 0) {
                throw new ApiException(409, 'ADMIN_ALREADY_EXISTS', 'An active Admin already exists. Select that account for an explicit password reset, or use employee management.');
            }
            $this->users->create(['employee_code' => Validator::text($code, 'employee_code', 30),
                'name' => Validator::text($name, 'name', 120), 'email' => $email, 'password_hash' => $hash,
                'role_code' => 'admin', 'status' => 'active', 'phone' => '']);
            return ['result' => 'created'];
        });
    }
}
