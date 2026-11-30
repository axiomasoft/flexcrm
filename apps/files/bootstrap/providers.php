<?php

declare(strict_types=1);

use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentVaultServiceProvider;
use Packman\PackmanServiceProvider;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\VaulterServiceProvider;
use Vaulter\Webhooks\VaulterWebhooksServiceProvider;

spl_autoload_register(static function (string $class): void {
    $prefix = 'FlexCrm\\Modules\\DocumentVault\\';
    if (str_starts_with($class, $prefix)) {
        $path = dirname(__DIR__, 3).'/modules/files/DocumentVault/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
});

return [
    DocumentVaultServiceProvider::class,
    PackmanServiceProvider::class,
    VaulterServiceProvider::class,
    VaulterMediaServiceProvider::class,
    VaulterDriveServiceProvider::class,
    VaulterDocumentsServiceProvider::class,
    ...(class_exists(VaulterWebhooksServiceProvider::class) ? [VaulterWebhooksServiceProvider::class] : []),
];
