<?php
declare(strict_types=1);

// PSR-4 autoloader mapping CNA\* -> lib/*

if (!defined('CNA_ROOT')) {
    define('CNA_ROOT', dirname(__DIR__));
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'CNA\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});
