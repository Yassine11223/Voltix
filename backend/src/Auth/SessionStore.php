<?php

declare(strict_types=1);

namespace Voltix\Auth;

interface SessionStore
{
    public function csrfToken(): string;
    public function verifyCsrf(string $token): void;
    public function identity(): ?array;
    public function establish(array $user): void;
    public function destroy(): void;
}
