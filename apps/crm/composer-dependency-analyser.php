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
        'AzGuard\Contracts\Sources\ProvidesGrants',
        'FlexChassis\Runtime\Tenancy\TenantTransactionRunner',
        'FlexChassis\Testing\TestGuardConfig',
        'FlexCrm\Modules\Attendance\Infrastructure\AttendanceServiceProvider',
    ])
    ->ignoreErrorsOnPackages([
        'axiomasoft/flex-outbox',
        'axiomasoft/flex-runtime',
        'axiomasoft/flex-wire',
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
        'axiomasoft/flex-sdk',
        'axiomasoft/packman',
        'axiomasoft/packman-modules',
        'axiomasoft/packman-panels',
        'axiomasoft/packman-plugins',
        'axiomasoft/packman-schema',
        'brick/math',
        'flexcrm/mod-attendance',
        'flexcrm/vertical-hospitality',
        'opis/json-schema',
        'rlanvin/php-rrule',
        'sabre/dav',
    ], [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnExtensions([
        'ext-sodium',
    ], [ErrorType::UNUSED_DEPENDENCY]);
