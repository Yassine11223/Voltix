<?php

declare(strict_types=1);

namespace Voltix\Config;

use RuntimeException;

final readonly class DatabaseConfig
{
    private function __construct(
        private string $host,
        private int $port,
        private string $name,
        private string $user,
        #[\SensitiveParameter] private string $password,
        private string $rootCertificate,
        private int $connectTimeout,
    ) {
    }

    public static function fromEnvironment(): self
    {
        $host = Environment::required('DB_HOST');
        $name = Environment::required('DB_NAME');
        $user = Environment::required('DB_USER');
        $password = Environment::required('DB_PASSWORD');
        $mode = Environment::required('DB_SSLMODE');
        $certificate = Environment::required('DB_SSLROOTCERT');

        // Do not allow DSN syntax (spaces, quotes, semicolons or extra hosts) in the host.
        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new RuntimeException('Database host configuration is invalid.');
        }

        // Part 1 deliberately targets the existing review database only.
        if ($name !== 'voltix_review') {
            throw new RuntimeException('This backend requires the configured review database.');
        }

        if ($mode !== 'verify-full') {
            throw new RuntimeException('Database TLS requires full certificate verification.');
        }

        $absolute = str_starts_with($certificate, '/')
            || preg_match('~^[A-Za-z]:[\\\\/]~', $certificate) === 1;
        if (!$absolute || strpbrk($certificate, ";\r\n") !== false
            || !is_file($certificate) || !is_readable($certificate)) {
            throw new RuntimeException('A readable absolute CA bundle path is required.');
        }

        return new self(
            $host,
            self::integer('DB_PORT', 1, 65535),
            $name,
            $user,
            $password,
            $certificate,
            self::integer('DB_CONNECT_TIMEOUT', 2, 30),
        );
    }

    public function dsn(): string
    {
        // PDO_PGSQL passes libpq options through. Quote its file path, including spaces
        // and apostrophes. Semicolons are rejected above because PDO rewrites them.
        $certificate = str_replace(['\\', "'"], ['\\\\', "\\'"], $this->rootCertificate);

        return sprintf(
            "pgsql:host=%s;port=%d;dbname=%s;sslmode=verify-full;sslrootcert='%s'",
            $this->host,
            $this->port,
            $this->name,
            $certificate,
        );
    }

    public function username(): string
    {
        return $this->user;
    }

    public function password(): string
    {
        return $this->password;
    }

    public function timeout(): int
    {
        return $this->connectTimeout;
    }

    public function __debugInfo(): array
    {
        return ['configuration' => '[redacted]', 'tls' => 'verify-full'];
    }

    private static function integer(string $name, int $minimum, int $maximum): int
    {
        $value = Environment::required($name);
        if (!preg_match('/^[0-9]{1,5}$/D', $value) || (int) $value < $minimum || (int) $value > $maximum) {
            throw new RuntimeException('Database numeric configuration is invalid.');
        }

        return (int) $value;
    }
}
