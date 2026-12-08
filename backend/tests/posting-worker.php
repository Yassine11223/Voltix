<?php

declare(strict_types=1);

// Each CLI worker dispatches one production route on its own verified disposable-cluster connection.
if (PHP_SAPI !== 'cli') { exit(1); }
require_once dirname(__DIR__) . '/autoload.php';
require_once __DIR__ . '/TestDatabase.php';

use Voltix\Application;
use Voltix\Http\Router;
use Voltix\Services;
use Voltix\Users\PostgresUsers;

try {
    [$script, $actorId, $path, $body] = $argv;
    $db = TestDatabase::connectAsRuntime();
    $db->exec("SET application_name TO 'voltix-posting-race'");
    $users = new PostgresUsers($db);
    $actor = $users->findById($actorId);
    $actor['permissions'] = $users->permissions($actor['role_code']);
    $services = new Services($db);
    $router = new Router(static fn () => $actor, static fn () => null);
    (require dirname(__DIR__) . '/routes.php')($router, $services);
    $response = (new Application($services->checkDatabase(...), $router))->handle(
        'POST', $path, ['Content-Type' => 'application/json'], base64_decode($body, true)
    );
    echo $response->status;
} catch (Throwable) {
    fwrite(STDERR, "Disposable posting worker failed.\n");
    exit(1);
}
