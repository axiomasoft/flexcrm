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
    ->ignoreErrorsOnExtensions([
        'ext-pdo_pgsql',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackages([
        'axiomasoft/flex-sdk',
        'axiomasoft/packman',
        'axiomasoft/packman-plugins',
        'axiomasoft/packman-schema',
        'axiomasoft/sockit',
        'axiomasoft/sockit-groups',
        'axiomasoft/sockit-posts',
        'axiomasoft/sockit-reactions',
        'axiomasoft/tenant',
        'axiomasoft/tenant-laravel',
        'brick/math',
    ], [ErrorType::UNUSED_DEPENDENCY]);
