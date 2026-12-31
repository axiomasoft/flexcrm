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
    ->ignoreErrorsOnPackage('flexcms/testing', [ErrorType::DEV_DEPENDENCY_IN_PROD])
    ->ignoreErrorsOnExtensions([
        'ext-pdo_pgsql',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackages([
        'flexcms/sdk',
        'flexcrm/crm-sdk',
        'axiomasoft/packman',
        'axiomasoft/packman-plugins',
        'axiomasoft/packman-schema',
        'axiomasoft/sockit',
        'axiomasoft/sockit-groups',
        'axiomasoft/sockit-posts',
        'axiomasoft/sockit-reactions',
        'brick/math',
    ], [ErrorType::UNUSED_DEPENDENCY]);
