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
        'ext-mbstring',
        'ext-sodium',
    ], [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackages([
        'axiomasoft/azguard',
        'axiomasoft/azguard-audit',
        'axiomasoft/azguard-scopes',
        'axiomasoft/packman',
        'axiomasoft/packman-modules',
        'axiomasoft/packman-panels',
        'axiomasoft/packman-plugins',
        'axiomasoft/packman-schema',
        'axiomasoft/tenant',
        'axiomasoft/tenant-laravel',
        'flexcms/foundation',
        'flexcms/kernel',
        'flexcms/panels',
        'flexcms/sdk',
        'flexcrm/crm-sdk',
        'flexcrm/mod-sites',
    ], [ErrorType::UNUSED_DEPENDENCY]);
