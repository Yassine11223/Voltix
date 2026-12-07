<?php

declare(strict_types=1);

namespace Voltix\Auth;

use Voltix\Http\ApiException;
use Voltix\Users\EmployeeInput;
use Voltix\Users\UserRepository;
use Voltix\Validation\Validator;

final class AuthService
{
    public function __construct(private readonly UserRepository $users, private readonly SessionStore $session)
    {
    }

    public function login(#[\SensitiveParameter] array $input): array
    {
        Validator::only($input, ['email', 'password']);
        $email = Validator::email($input['email'] ?? null);
        $password = $input['password'] ?? null;
        if (!is_string($password) || $password === '' || strlen($password) > 72 || preg_match('/[\x00-\x1f\x7f]/', $password)) {
            throw ApiException::validation(['password' => 'Enter a password of at most 72 bytes without control characters.']);
        }
        // Verify before taking locks; check the same account version again under lock.
        $candidate = $this->users->findByEmail($email);
        $verified = password_verify($password, $candidate['password_hash'] ?? Passwords::DUMMY_HASH);
        if (!$verified || $candidate === null || $candidate['status'] !== 'active') {
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'Email or password is incorrect.');
        }
        $rehash = Passwords::needsRehash($candidate['password_hash']) ? Passwords::rehashVerified($password) : null;
        $user = $this->users->transaction(function () use ($candidate, $rehash): array {
            $current = $this->users->findById((string) $candidate['id'], true);
            if ($current === null || $current['status'] !== 'active'
                || !hash_equals(Authorization::version($candidate), Authorization::version($current))) {
                throw new ApiException(401, 'INVALID_CREDENTIALS', 'Email or password is incorrect.');
            }
            return $this->users->recordLogin((string) $current['id'], $rehash);
        });
        $user['permissions'] = $this->users->permissions($user['role_code']);
        Authorization::requireAccess($user);
        $this->session->establish($user);
        return ['user' => EmployeeInput::publicUser($user), 'permissions' => $user['permissions'], 'csrf_token' => $this->session->csrfToken()];
    }

    public function current(): array
    {
        $identity = $this->session->identity();
        if ($identity === null) {
            throw ApiException::unauthorized();
        }
        $user = $this->users->findById($identity['user_id']);
        if ($user === null || $user['status'] !== 'active' || !hash_equals($identity['account_version'], Authorization::version($user))) {
            $this->session->destroy();
            throw ApiException::unauthorized();
        }
        $user['permissions'] = $this->users->permissions($user['role_code']);
        Authorization::requireAccess($user);
        return $user;
    }
}
