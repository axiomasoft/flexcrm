<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

require_once __DIR__.'/app/Workspace/OfficeRuntime.php';
App\Workspace\OfficeRuntime::registerAdapters(office: true);

return (new Configuration())
    ->disableComposerAutoloadPathScan()
    ->addPathsToScan([
        __DIR__.'/app',
        __DIR__.'/bootstrap',
        __DIR__.'/config',
        __DIR__.'/routes',
    ], false)
    ->ignoreErrorsOnPackage('flexcms/testing', [ErrorType::DEV_DEPENDENCY_IN_PROD])
    ->ignoreErrorsOnPackages([
        'flexcms/outbox',
        'flexcms/wire',
        'symfony/http-foundation',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtensions([
        'ext-ctype',
        'ext-pdo',
        'ext-pdo_pgsql',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackages([
        'axiomasoft/azguard-audit',
        'axiomasoft/azguard-scopes',
        'axiomasoft/commerz',
        'axiomasoft/commerz-b2b',
        'axiomasoft/commerz-catalog',
        'axiomasoft/commerz-inventory',
        'axiomasoft/commerz-pricing',
        'axiomasoft/commerz-promotions',
        'axiomasoft/commerz-sales',
        'axiomasoft/commerz-shipping',
        'axiomasoft/commerz-stored-value',
        'axiomasoft/commerz-subscriptions',
        'axiomasoft/packman',
        'axiomasoft/packman-modules',
        'axiomasoft/packman-panels',
        'axiomasoft/packman-plugins',
        'axiomasoft/packman-schema',
        'brick/math',
        'flexcms/panels',
        'flexcrm/crm-sdk',
        'flexcrm/vertical-hospitality',
        'rlanvin/php-rrule',
        'sabre/dav',
    ], [ErrorType::UNUSED_DEPENDENCY]);
