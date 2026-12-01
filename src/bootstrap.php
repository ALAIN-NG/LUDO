<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ludo\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

return require dirname(__DIR__) . '/config.php';
