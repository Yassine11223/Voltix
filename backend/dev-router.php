<?php

declare(strict_types=1);

// Development only. Keep backend/public as the document root; never return false
// and let PHP serve arbitrary files from the repository.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
header_remove('X-Powered-By');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$reject = static function (int $status, string $message): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $message;
    }
    exit;
};

$port = (string) ($_SERVER['SERVER_PORT'] ?? '');
if (PHP_SAPI !== 'cli-server'
    || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    || !in_array(strtolower($_SERVER['HTTP_HOST'] ?? ''), ['127.0.0.1:' . $port, 'localhost:' . $port], true)
    || getenv('APP_ENV') !== 'development'
    || getenv('SESSION_COOKIE_SECURE') !== 'false') {
    $reject(403, 'Local development server only.');
}

$path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
if ($path === '/api' || str_starts_with($path, '/api/')) {
    // Preserve the original URI, query, HTTP method, headers and body.
    require __DIR__ . '/public/index.php';
    return true;
}

$publicPages = [
    '/index.html', '/supplier-request.html',
    '/pages/dashboard.html', '/pages/products.html', '/pages/inventory.html',
    '/pages/suppliers.html', '/pages/pos.html', '/pages/sales.html',
    '/pages/returns.html', '/pages/reports.html', '/pages/users.html', '/pages/settings.html',
];
$isPublicPath = static fn (string $value): bool => in_array($value, $publicPages, true)
    || preg_match('~^/(?:css/[A-Za-z0-9_-]+\.css|js/[A-Za-z0-9_-]+\.js|assets/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\.(?:avif|gif|ico|jpe?g|png|svg|webp|woff2?|ttf|otf|mp3|wav|ogg))$~D', $value) === 1;

$path = rawurldecode($path);
if ($path === '/') {
    $path = '/index.html';
}
if (!$isPublicPath($path)) {
    $reject(404, 'Not found.');
}

$root = realpath(dirname(__DIR__));
$file = $root === false ? false : realpath($root . $path);
$prefix = $root . DIRECTORY_SEPARATOR;
if ($file === false || !is_file($file) || !is_readable($file)
    || strncasecmp($file, $prefix, strlen($prefix)) !== 0
    // Recheck the resolved target so a link cannot expose a private file.
    || !$isPublicPath('/' . str_replace('\\', '/', substr($file, strlen($prefix))))) {
    $reject(404, 'Not found.');
}

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    $reject(405, 'Method not allowed.');
}

$types = [
    'html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8',
    'js' => 'text/javascript; charset=utf-8', 'avif' => 'image/avif',
    'gif' => 'image/gif', 'ico' => 'image/x-icon', 'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg', 'png' => 'image/png', 'svg' => 'image/svg+xml',
    'webp' => 'image/webp', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
    'ttf' => 'font/ttf', 'otf' => 'font/otf', 'mp3' => 'audio/mpeg',
    'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
];
header('Content-Type: ' . $types[pathinfo($path, PATHINFO_EXTENSION)]);
header('Content-Length: ' . filesize($file));
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    readfile($file);
}
return true;
