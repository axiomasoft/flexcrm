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
        'CentralAiMeteringAuthorityServiceProvider',
        'CentralBillingEntitlementsServiceProvider',
        'FlexChassis\Testing\TestGuardConfig',
        'Laravel\Fortify\Features',
    ])
    ->ignoreErrorsOnPackages([
        'axiomasoft/flex-outbox',
        'axiomasoft/flex-runtime',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtensions([
        'ext-pdo',
        'ext-pdo_pgsql',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackages([
        'axiomasoft/billium-contracts',
        'axiomasoft/billium-core',
        'axiomasoft/billium-server',
        'axiomasoft/commerz',
        'axiomasoft/commerz-pricing',
        'axiomasoft/commerz-promotions',
        'axiomasoft/commerz-sales',
        'axiomasoft/controllm',
        'axiomasoft/controllm-contracts',
        'axiomasoft/controllm-laravel',
        'axiomasoft/controllm-tariffler',
        'axiomasoft/flex-sdk',
        'axiomasoft/packman',
        'axiomasoft/packman-plugins',
        'axiomasoft/packman-schema',
        'axiomasoft/tariffler-quotas',
        'axiomasoft/tariffler-sponsorship',
        'axiomasoft/tenant',
        'axiomasoft/tenant-laravel',
        'axiomasoft/tenant-postgres',
        'brick/math',
    ], [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnExtensions([
        'ext-bcmath',
        'ext-sodium',
    ], [ErrorType::UNUSED_DEPENDENCY]);
