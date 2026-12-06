<?php

declare(strict_types=1);

use Voltix\Application;
use Voltix\Config\DatabaseConfig;
use Voltix\Config\Environment;
use Voltix\Database\Connection;

require_once __DIR__ . '/src/Config/Environment.php';
require_once __DIR__ . '/src/Config/DatabaseConfig.php';
require_once __DIR__ . '/src/Database/Connection.php';
require_once __DIR__ . '/src/Http/JsonResponse.php';
require_once __DIR__ . '/src/Application.php';

return new Application(static function (): void {
    // Anchor to the repository, never the request URL or current working directory.
    // Load/connect lazily: 404/405 responses work without credentials or a database.
    Environment::loadRoot();
    Connection::check(DatabaseConfig::fromEnvironment());
});
