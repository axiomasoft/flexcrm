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
    ])
    ->ignoreErrorsOnPackages([
        'axiomasoft/flex-outbox',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtensions([
        'ext-filter',
        'ext-pdo_pgsql',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackages([
        'axiomasoft/chatom-forum',
        'axiomasoft/flex-sdk',
        'axiomasoft/packman',
        'axiomasoft/packman-plugins',
        'axiomasoft/packman-schema',
        'axiomasoft/tenant',
        'axiomasoft/tenant-laravel',
        'brick/math',
    ], [ErrorType::UNUSED_DEPENDENCY]);
