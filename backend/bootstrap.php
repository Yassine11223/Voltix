<?php

declare(strict_types=1);

use Voltix\Application;
use Voltix\Http\Router;
use Voltix\Http\Request;
use Voltix\Services;

require_once __DIR__ . '/src/Config/Environment.php';
require_once __DIR__ . '/src/Config/DatabaseConfig.php';
require_once __DIR__ . '/src/Database/Connection.php';
require_once __DIR__ . '/src/Http/JsonResponse.php';
require_once __DIR__ . '/src/Application.php';
require_once __DIR__ . '/autoload.php';

$services = new Services();
$router = new Router($services->currentUser(...), static fn (Request $request) => $services->session()->verifyCsrf($request->header('X-CSRF-Token')));
(require __DIR__ . '/routes.php')($router, $services);

// Route registration, connections and sessions stay lazy; 404/405 need no private configuration.
return new Application($services->checkDatabase(...), $router);
