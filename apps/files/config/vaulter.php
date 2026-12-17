<?php

declare(strict_types=1);

use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FlexCrmVaulterTenantResolver;

return [
    'database' => ['connection' => 'pgsql', 'table_prefix' => 'v_', 'write_guard' => true],
    'ids' => ['strategy' => 'uuid7', 'host_keys' => 'uuid'],
    'tenancy' => [
        'enabled' => true,
        // Files restores and verifies the company frame before Vaulter handles a request or job.
        'resolver' => FlexCrmVaulterTenantResolver::class,
        'rls' => true,
    ],
    'security' => ['accepted_risks' => []],
    'modules' => ['core' => true, 'media' => true, 'drive' => true, 'documents' => true, 'webhooks' => false],
    'routes' => ['prefix' => 'api/vaulter', 'middleware' => [
        'authenticated' => ['api', RequireFilesScope::class, 'auth'],
        'public' => [RequireFilesScope::class],
        'hub' => [RequireFilesScope::class],
    ]],
    'outbox' => [],
    'idempotency' => ['ttl_seconds' => 86400],
    'schedule' => ['enabled' => false],
    'observability' => [],
    'models' => [],
];
