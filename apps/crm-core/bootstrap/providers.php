<?php

declare(strict_types=1);

use App\Tenancy\TenantRuntimeServiceProvider;
use FlexCrm\Modules\AccessControl\Infrastructure\AccessControlServiceProvider;
use FlexCrm\Modules\OrgStructure\Infrastructure\OrgStructureServiceProvider;
use Tenant\Laravel\TenantServiceProvider;

// The scaffold's lockfile has no App namespace mapping.
require_once dirname(__DIR__).'/app/Tenancy/TenantRuntimeServiceProvider.php';
require_once dirname(__DIR__).'/app/Http/Middleware/EnsureFeatureLicensed.php';
require_once dirname(__DIR__, 3).'/modules/crm-core/OrgStructure/src/Infrastructure/OrgStructureServiceProvider.php';
require_once dirname(__DIR__, 3).'/modules/crm-core/AccessControl/src/Infrastructure/AccessControlServiceProvider.php';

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
    OrgStructureServiceProvider::class,
    AccessControlServiceProvider::class,
];
