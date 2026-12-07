<?php

declare(strict_types=1);

namespace Voltix\Users;

use Closure;
use Voltix\Auth\Authorization;
use Voltix\Http\ApiException;
use Voltix\Validation\Validator;

final class EmployeeService
{
    public function __construct(private readonly UserRepository $users)
    {
    }

    public function list(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['users:write'], ['admin']);
        $result = $this->users->list(EmployeeInput::filters($query));
        $result['items'] = array_map(EmployeeInput::publicUser(...), $result['items']);
        return $result;
    }

    public function get(array $actor, string $id): array
    {
        Authorization::requireAccess($actor, ['users:write'], ['admin']);
        return EmployeeInput::publicUser($this->find(Validator::id($id)));
    }

    public function create(array $actor, #[\SensitiveParameter] array $input): array
    {
        Authorization::requireAccess($actor, ['users:write'], ['admin']);
        $fields = EmployeeInput::fields($input, true);
        return $this->write($actor, fn (): array => $this->users->create($fields));
    }

    public function update(array $actor, string $id, #[\SensitiveParameter] array $input): array
    {
        Authorization::requireAccess($actor, ['users:write'], ['admin']);
        $id = Validator::id($id);
        $fields = EmployeeInput::fields($input, false);
        return $this->write($actor, function () use ($actor, $id, $fields): array {
            $target = $this->find($id, true);
            $role = $fields['role_code'] ?? $target['role_code'];
            $status = $fields['status'] ?? $target['status'];
            if ($id === (string) $actor['id'] && ($role !== 'admin' || $status !== 'active')) {
                throw new ApiException(409, 'SELF_REMOVAL_FORBIDDEN', 'You cannot demote or suspend your own account.');
            }
            if ($target['role_code'] === 'admin' && $target['status'] === 'active'
                && ($role !== 'admin' || $status !== 'active') && $this->users->activeAdminCount() <= 1) {
                throw new ApiException(409, 'LAST_ADMIN', 'The last active administrator must be retained.');
            }
            return $this->users->update($id, $fields);
        });
    }

    private function write(array $actor, Closure $operation): array
    {
        return $this->users->transaction(function () use ($actor, $operation): array {
            $this->users->lockAdministration();
            $current = $this->find((string) $actor['id'], true);
            Authorization::requireAccess($current + ['permissions' => $this->users->permissions($current['role_code'])], ['users:write'], ['admin']);
            if (!hash_equals(Authorization::version($actor), Authorization::version($current))) {
                throw ApiException::unauthorized();
            }
            return EmployeeInput::publicUser($operation());
        });
    }

    private function find(string $id, bool $lock = false): array
    {
        $user = $this->users->findById($id, $lock);
        if ($user === null) {
            throw new ApiException(404, 'USER_NOT_FOUND', 'Employee not found.');
        }
        return $user;
    }
}
