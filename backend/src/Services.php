<?php

declare(strict_types=1);

namespace Voltix;

use PDO;
use RuntimeException;
use Voltix\Auth\AuthService;
use Voltix\Auth\NativeSession;
use Voltix\Auth\SessionStore;
use Voltix\Config\DatabaseConfig;
use Voltix\Config\Environment;
use Voltix\Config\SessionConfig;
use Voltix\Database\Connection;
use Voltix\Http\ApiException;
use Voltix\Users\EmployeeService;
use Voltix\Users\PostgresUsers;

final class Services
{
    private ?PDO $connection = null;
    private ?SessionStore $session = null;
    private bool $loaded = false;

    /** Explicit dependency injection for local tests; production never accepts a test DSN or TLS bypass. */
    public function __construct(?PDO $connection = null, ?SessionStore $session = null)
    {
        $this->connection = $connection;
        $this->session = $session;
    }

    private function environment(): void
    {
        if (!$this->loaded) {
            try {
                Environment::loadRoot();
            } catch (RuntimeException) {
                throw ApiException::unavailable();
            }
            $this->loaded = true;
        }
    }

    public function connection(): PDO
    {
        if ($this->connection !== null) {
            return $this->connection;
        }
        $this->environment();
        if ($this->connection === null) {
            try {
                $this->connection = Connection::open(DatabaseConfig::fromEnvironment());
            } catch (RuntimeException) {
                throw ApiException::unavailable();
            }
        }
        return $this->connection;
    }

    public function session(): SessionStore
    {
        if ($this->session !== null) {
            return $this->session;
        }
        $this->environment();
        if ($this->session === null) {
            try {
                $this->session = new NativeSession(SessionConfig::fromEnvironment());
            } catch (RuntimeException) {
                throw ApiException::unavailable();
            }
        }
        return $this->session;
    }

    public function checkDatabase(): void
    {
        // The same lazy configured PDO connection as other endpoints; no session or application tables.
        Connection::probe($this->connection());
    }

    public function users(): PostgresUsers
    {
        return new PostgresUsers($this->connection());
    }

    public function auth(): AuthService
    {
        return new AuthService($this->users(), $this->session());
    }

    public function currentUser(): array
    {
        if ($this->session()->identity() === null) {
            throw ApiException::unauthorized();
        }
        return $this->auth()->current();
    }

    public function employees(): EmployeeService
    {
        return new EmployeeService($this->users());
    }
}
