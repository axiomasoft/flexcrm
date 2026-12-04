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
        'FlexCrm\Ai\Providers\AppServiceProvider',
    ])
    ->ignoreErrorsOnPackages([
        'axiomasoft/flex-outbox',
        'axiomasoft/flex-runtime',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtensions([
        'ext-pdo_pgsql',
    ], [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackages([
        'agentools/chatom',
        'agentools/platform-core',
        'agentools/platform-knowledge',
        'agentools/platform-model-adapter',
        'agentools/platform-postgres',
        'agentools/sdk',
        'axiomasoft/controllm',
        'axiomasoft/controllm-contracts',
        'axiomasoft/flex-sdk',
        'axiomasoft/tenant',
        'axiomasoft/tenant-laravel',
        'axiomasoft/vaulter-ai-agentools',
        'axiomasoft/vaulter-ai-laravel-ai',
        'brick/math',
        'knowkit/agentools-bridge',
        'knowkit/answer',
        'knowkit/chatom',
        'knowkit/context-compilers',
        'knowkit/core',
        'knowkit/http',
        'knowkit/laravel',
        'knowkit/pgvector',
        'wapmorgan/morphos',
    ], [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnExtensions([
        'ext-curl',
        'ext-dom',
        'ext-mbstring',
        'ext-openssl',
        'ext-sodium',
    ], [ErrorType::UNUSED_DEPENDENCY]);
