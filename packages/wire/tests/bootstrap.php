<?php

declare(strict_types=1);

foreach ([__DIR__.'/../vendor/autoload.php', __DIR__.'/../../kernel/vendor/autoload.php', __DIR__.'/../../../vendor/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
    }
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'FlexChassis\\Wire\\';
    if (str_starts_with($class, $prefix)) {
        $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
        $file = str_starts_with($relative, 'Tests/')
            ? __DIR__.'/'.substr($relative, 6).'.php'
            : __DIR__.'/../src/'.$relative.'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
