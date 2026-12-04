<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

return (new Configuration())
    ->disableComposerAutoloadPathScan()
    ->addPathsToScan([
        __DIR__.'/app',
        __DIR__.'/bootstrap',
        __DIR__.'/config',
        __DIR__.'/routes',
    ], false)
    ->ignoreUnknownClasses([
        'FlexChassis\Testing\TestGuardConfig',
        'Vaulter\Webhooks\VaulterWebhooksServiceProvider',
    ])
    ->ignoreErrorsOnPackages([
        'symfony/http-foundation',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtensions([
        'ext-pdo_pgsql',
        'ext-sodium',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackages([
        'agentools/sdk',
        'axiomasoft/azguard',
        'axiomasoft/flex-kernel',
        'axiomasoft/flex-wire',
        'axiomasoft/packman-plugins',
        'axiomasoft/packman-schema',
        'axiomasoft/tenant',
        'axiomasoft/tenant-laravel',
        'axiomasoft/vaulter-ai-collaboration',
        'axiomasoft/vaulter-ai-core',
        'axiomasoft/vaulter-ai-documents',
        'axiomasoft/vaulter-ai-sheets',
        'axiomasoft/vaulter-editor-pro-exchange',
        'brick/math',
    ], [ErrorType::UNUSED_DEPENDENCY]);
