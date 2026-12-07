<?php

declare(strict_types=1);

namespace Voltix\Auth;

use Closure;
use RuntimeException;
use Voltix\Config\SessionConfig;
use Voltix\Http\ApiException;

final class NativeSession implements SessionStore
{
    private readonly Closure $clock;

    public function __construct(private readonly SessionConfig $configuration, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    private function start(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            ini_set('session.use_trans_sid', '0');
            ini_set('session.gc_maxlifetime', (string) $this->configuration->absoluteSeconds);
            session_name('VOLTIXSESSID');
            session_cache_limiter('');
            session_set_cookie_params($this->cookieOptions());
            if (!session_start()) {
                throw new RuntimeException('A session could not be started.');
            }
        }
        $now = ($this->clock)();
        if (isset($_SESSION['created_at']) && ($now - $_SESSION['created_at'] >= $this->configuration->absoluteSeconds
            || $now - ($_SESSION['last_seen'] ?? 0) >= $this->configuration->idleSeconds)) {
            $_SESSION = [];
            if (!session_regenerate_id(true)) {
                throw new RuntimeException('An expired session could not be replaced.');
            }
        }
        $_SESSION['created_at'] ??= $now;
        $_SESSION['last_seen'] = $now;
    }

    private function cookieOptions(): array
    {
        return ['lifetime' => 0, 'path' => '/api', 'domain' => '', 'secure' => $this->configuration->secure,
            'httponly' => true, 'samesite' => 'Strict'];
    }

    public function csrfToken(): string
    {
        $this->start();
        return $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
    }

    public function verifyCsrf(string $token): void
    {
        $this->start();
        if (strlen($token) !== 64 || !isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
            throw new ApiException(403, 'CSRF_FAILED', 'The CSRF token is missing or invalid.');
        }
    }

    public function identity(): ?array
    {
        $this->start();
        if (!isset($_SESSION['user_id'], $_SESSION['account_version'])) {
            return null;
        }
        return ['user_id' => $_SESSION['user_id'], 'account_version' => $_SESSION['account_version']];
    }

    public function establish(array $user): void
    {
        $this->start();
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('A session identifier could not be rotated.');
        }
        $now = ($this->clock)();
        $_SESSION = ['user_id' => (string) $user['id'], 'account_version' => Authorization::version($user),
            'csrf_token' => bin2hex(random_bytes(32)), 'created_at' => $now, 'last_seen' => $now];
    }

    public function destroy(): void
    {
        $this->start();
        $_SESSION = [];
        if (!session_destroy()) {
            throw new RuntimeException('A session could not be destroyed.');
        }
        $options = $this->cookieOptions();
        unset($options['lifetime']);
        $options['expires'] = time() - 3600;
        setcookie(session_name(), '', $options);
        session_id('');
    }
}
