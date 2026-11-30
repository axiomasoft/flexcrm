<?php

declare(strict_types=1);

use App\Tenancy\TenantRuntimeServiceProvider;
use Tenant\Laravel\TenantServiceProvider;

// The scaffold's lockfile has no App namespace mapping.
require_once dirname(__DIR__).'/app/Tenancy/TenantRuntimeServiceProvider.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\Tenancy\\')) {
        $file = dirname(__DIR__).'/app/Tenancy/'.substr($class, strlen('App\\Tenancy\\')).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

return [
    TenantRuntimeServiceProvider::class,
    TenantServiceProvider::class,
];
