<?php

declare(strict_types=1);

// Keep the existing dependency-free PHP foundation; no Composer install is needed.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Voltix\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
