<?php

declare(strict_types=1);

use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentAclAndHoldServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentVaultServiceProvider;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Providers\OfficeCollabServiceProvider;
use Packman\PackmanServiceProvider;
use Vaulter\AzGuard\VaulterAzGuardServiceProvider;
use Vaulter\Collaboration\VaulterCollaborationServiceProvider;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\VaulterServiceProvider;
use Vaulter\Webhooks\VaulterWebhooksServiceProvider;

spl_autoload_register(static function (string $class): void {
    $prefix = 'FlexCrm\\Modules\\OfficeCollab\\';
    if (str_starts_with($class, $prefix)) {
        $path = dirname(__DIR__, 3).'/modules/files/OfficeCollab/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($path)) {
            require_once $path;
        }

        return;
    }
    foreach (['FlexCrm\\Modules\\DocumentVault\\', 'DocumentVault\\Infrastructure\\Vaulter\\'] as $prefix) {
        if (str_starts_with($class, $prefix)) {
            $base = $prefix === 'DocumentVault\\Infrastructure\\Vaulter\\' ? '/Infrastructure/Vaulter/' : '/';
            $path = dirname(__DIR__, 3).'/modules/files/DocumentVault/src'.$base.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) {
                require_once $path;
            }
        }
    }
});

return [
    DocumentVaultServiceProvider::class,
    DocumentAclAndHoldServiceProvider::class,
    OfficeCollabServiceProvider::class,
    PackmanServiceProvider::class,
    VaulterServiceProvider::class,
    VaulterMediaServiceProvider::class,
    VaulterDriveServiceProvider::class,
    VaulterAzGuardServiceProvider::class,
    VaulterDocumentsServiceProvider::class,
    VaulterCollaborationServiceProvider::class,
    ...(class_exists(VaulterWebhooksServiceProvider::class) ? [VaulterWebhooksServiceProvider::class] : []),
];
