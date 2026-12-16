<?php

declare(strict_types=1);

// Composer is preferred; the fallback permits checks in a clean source checkout.
$autoload = dirname(__DIR__).'/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Trademinator\\Profit\\';
        if (str_starts_with($class, $prefix)) {
            $file = dirname(__DIR__).'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
}
