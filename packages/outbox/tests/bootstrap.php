<?php

declare(strict_types=1);

foreach ([
    __DIR__.'/../vendor/autoload.php',
    __DIR__.'/../../kernel/vendor/autoload.php',
    __DIR__.'/../../../vendor/autoload.php',
] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
    }
}

$installerFile = __DIR__.'/../database/migrations/integration_schema_installer.php';
if (is_file($installerFile)) {
    require_once $installerFile;
}

spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'FlexChassis\\Outbox\\Tests\\' => __DIR__.'/',
        'FlexChassis\\Outbox\\' => __DIR__.'/../src/',
        'FlexChassis\\Wire\\' => __DIR__.'/../../wire/src/',
        'FlexChassis\\Kernel\\' => __DIR__.'/../../kernel/src/',
    ];

    foreach ($prefixes as $prefix => $baseDir) {
        if (str_starts_with($class, $prefix)) {
            $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
            $file = $baseDir.$relative.'.php';
            if (is_file($file)) {
                require_once $file;
            }

            return;
        }
    }
});
