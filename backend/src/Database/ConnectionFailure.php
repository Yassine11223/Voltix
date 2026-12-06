<?php

declare(strict_types=1);

namespace Voltix\Database;

use PDOException;
use RuntimeException;

/** Stores only an allowlisted category/explanation, never the original driver error. */
final class ConnectionFailure extends RuntimeException
{
    private function __construct(public readonly string $category, string $explanation)
    {
        parent::__construct($explanation);
    }

    public static function driverMissing(): self
    {
        return new self('DRIVER_MISSING', 'PDO_PGSQL is not enabled in this PHP executable.');
    }

    public static function queryFailed(): self
    {
        return new self('QUERY_FAILED', 'The connection opened, but SELECT 1 did not complete successfully.');
    }

    public static function fromPdo(#[\SensitiveParameter] PDOException $error, bool $duringQuery = false): self
    {
        // Native messages are inspected in memory only. Never echo, log, retain or
        // interpolate their contents into the returned exception (including previous).
        $message = strtolower($error->getMessage());
        $state = (string) $error->getCode();

        foreach ([
            ['DSN_INVALID', ['invalid connection option', 'missing "="', 'unterminated quoted string'],
                'libpq rejected the connection options. Check the PDO DSN construction.'],
            ['TLS_CA_FILE', ['root certificate file', 'could not read certificate', 'could not load certificate',
                'no certificate or crl found', 'no certificate found', 'no start line'],
                'libpq could not load the configured CA bundle. Check its readable PEM contents, not just whether the file exists.'],
            ['TLS_HOSTNAME', ['does not match host name', 'does not match hostname', 'hostname mismatch'],
                'The server certificate does not match the configured hostname. Use the exact Neon DNS hostname; retain verify-full.'],
            ['TLS_CERTIFICATE', ['certificate verify failed', 'certificate verification failed', 'unable to get local issuer',
                'self-signed certificate', 'certificate has expired'],
                'The TLS certificate chain could not be verified. Check the trusted CA bundle, system clock, and any TLS-intercepting proxy; retain verify-full.'],
            ['TLS_UNSUPPORTED', ['ssl is not enabled', 'does not support ssl', 'sslmode value "verify-full" invalid'],
                'The client or server does not support the required verified TLS connection. Check the libpq build and selected endpoint.'],
            ['TLS_HANDSHAKE', ['ssl error', 'tls error', 'ssl syscall', 'ssl connection', 'tls handshake'],
                'The TLS handshake or encrypted connection failed. Check the PHP/libpq build and network interception; verification remains enabled.'],
            ['AUTHENTICATION_FAILED', ['password authentication failed', 'authentication failed', 'no password supplied',
                'password is required', 'role does not exist'],
                'The server rejected authentication. Check the SQL role/password pair for the selected Neon endpoint; the password must be the literal value, not URL-encoded.'],
            ['DATABASE_NOT_FOUND', ['database does not exist'],
                'The selected endpoint does not contain the configured review database. Check its Neon project/branch selection.'],
            ['ACCESS_DENIED', ['permission denied for database', 'no pg_hba.conf entry', 'ip address is not allowed',
                'ip address not allowed', 'ip allowlist'],
                'The server rejected database or network access. Check the existing role access and Neon network restrictions.'],
            ['ENDPOINT_UNAVAILABLE', ['endpoint is disabled', 'endpoint is not active', 'endpoint not found',
                'compute is not active', 'could not wake', 'too many connections'],
                'The Neon endpoint is unavailable or at its connection limit. Check compute status and retry later.'],
            ['DNS_FAILED', ['could not translate host name', 'could not resolve hostname', 'name or service not known'],
                'This PHP/libpq process could not resolve the configured hostname.'],
            ['CONNECTION_TIMEOUT', ['timeout expired', 'connection timed out'],
                'The connection or startup handshake timed out. TCP reachability alone does not confirm a successful Neon startup/TLS/authentication handshake.'],
            ['CONNECTION_REFUSED', ['connection refused', 'actively refused'],
                'The destination refused the connection from this PHP process.'],
            ['NETWORK_FAILED', ['network is unreachable', 'no route to host', 'server closed the connection unexpectedly',
                'connection reset', 'could not connect to server'],
                'The network connection failed or was closed before the request completed.'],
        ] as [$category, $patterns, $explanation]) {
            foreach ($patterns as $pattern) {
                if (str_contains($message, $pattern)) {
                    return new self($category, $explanation);
                }
            }
        }

        // Some libpq messages insert a quoted identifier between these words.
        if (preg_match('/database [^\r\n]* does not exist/', $message)) {
            return new self('DATABASE_NOT_FOUND', 'The configured review database does not exist at the selected endpoint.');
        }
        if (preg_match('/role [^\r\n]* does not exist/', $message) || in_array($state, ['28P01', '28000'], true)) {
            return new self('AUTHENTICATION_FAILED', 'The server rejected the configured SQL role or password.');
        }
        if ($state === '3D000') {
            return new self('DATABASE_NOT_FOUND', 'The configured review database does not exist at the selected endpoint.');
        }
        if ($state === '42501') {
            return new self('ACCESS_DENIED', 'The server denied access to the requested database operation.');
        }

        return $duringQuery ? self::queryFailed() : new self(
            'CONNECTION_FAILED_UNCLASSIFIED',
            'libpq rejected the connection without a recognized error signature. No raw driver text is printed; this category is not a confirmed authentication or TLS diagnosis.',
        );
    }
}
