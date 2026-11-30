<?php

declare(strict_types=1);

// The cell lockfiles predate the chassis packages. Resolve the checked-in packages
// when their Composer autoload mappings are not installed yet.
spl_autoload_register(static function (string $class): void {
    $parts = explode('\\', $class, 3);
    if (count($parts) !== 3 || $parts[0] !== 'FlexChassis') {
        return;
    }

    $package = match ($parts[1]) {
        'Kernel', 'Runtime', 'Wire', 'Outbox', 'Testing' => strtolower($parts[1]),
        default => null,
    };
    if ($package !== null) {
        $file = dirname(__DIR__, 2).'/'.$package.'/src/'.str_replace('\\', '/', $parts[2]).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
