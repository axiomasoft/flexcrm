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
        'Vaulter\Webhooks\VaulterWebhooksServiceProvider',
    ])
    ->ignoreErrorsOnPackage('flexcms/testing', [ErrorType::DEV_DEPENDENCY_IN_PROD])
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
        'axiomasoft/packman-plugins',
        'axiomasoft/packman-schema',
        'axiomasoft/vaulter-ai-collaboration',
        'axiomasoft/vaulter-ai-core',
        'axiomasoft/vaulter-ai-documents',
        'axiomasoft/vaulter-ai-sheets',
        'axiomasoft/vaulter-editor-pro-exchange',
        'brick/math',
        'flexcrm/crm-sdk',
    ], [ErrorType::UNUSED_DEPENDENCY]);
