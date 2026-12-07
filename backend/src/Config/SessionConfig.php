<?php

declare(strict_types=1);

namespace Voltix\Config;

use RuntimeException;

final readonly class SessionConfig
{
    public function __construct(public bool $secure = true, public int $idleSeconds = 1800, public int $absoluteSeconds = 28800)
    {
        if ($idleSeconds < 60 || $idleSeconds > 28800 || $absoluteSeconds < $idleSeconds || $absoluteSeconds > 86400) {
            throw new RuntimeException('Session timeout configuration is invalid.');
        }
    }

    public static function fromEnvironment(): self
    {
        $secure = getenv('SESSION_COOKIE_SECURE');
        if ($secure !== false && !in_array($secure, ['true', 'false'], true)) {
            throw new RuntimeException('Session cookie configuration is invalid.');
        }
        if ($secure === 'false' && (getenv('APP_ENV') !== 'development'
            || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true))) {
            throw new RuntimeException('Insecure session cookies are restricted to loopback development.');
        }
        return new self($secure !== 'false', self::seconds('SESSION_IDLE_SECONDS', 1800), self::seconds('SESSION_ABSOLUTE_SECONDS', 28800));
    }

    private static function seconds(string $key, int $default): int
    {
        $value = getenv($key);
        if ($value === false) {
            return $default;
        }
        if (!preg_match('/^[0-9]{2,5}$/D', $value)) {
            throw new RuntimeException('Session timeout configuration is invalid.');
        }
        return (int) $value;
    }
}
