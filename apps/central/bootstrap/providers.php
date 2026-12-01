<?php

declare(strict_types=1);

use FlexCrm\Modules\AiMetering\Infrastructure\AiMeteringServiceProvider;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\GlobalIdentityServiceProvider;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningServiceProvider;
use FlexCrm\Modules\SaasBilling\Infrastructure\SaasBillingServiceProvider;

$root = dirname(__DIR__, 3).'/modules/central';
spl_autoload_register(static function (string $class) use ($root): void {
    foreach (['Provisioning', 'GlobalIdentity', 'Entitlements', 'AiMetering', 'SaasBilling'] as $module) {
        $prefix = "FlexCrm\\Modules\\{$module}\\";
        if (str_starts_with($class, $prefix)) {
            $path = $root.'/'.$module.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) {
                require_once $path;
            }
            return;
        }
    }
});

return [
    GlobalIdentityServiceProvider::class,
    EntitlementsServiceProvider::class,
    AiMeteringServiceProvider::class,
    ProvisioningServiceProvider::class,
    SaasBillingServiceProvider::class,
];
