<?php

declare(strict_types=1);

use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningServiceProvider;

$root = dirname(__DIR__, 3).'/modules/control-plane';
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'FlexCrm\\Modules\\Provisioning\\';
    if (str_starts_with($class, $prefix)) {
        $path = $root.'/Provisioning/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
});
require_once $root.'/Entitlements/src/Infrastructure/EntitlementsServiceProvider.php';

return [
    EntitlementsServiceProvider::class,
    ProvisioningServiceProvider::class,
];
