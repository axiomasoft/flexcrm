<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Providers;

use FlexChassis\Runtime\SqlGuardChain;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DynamicProcesses\Application\Projection\Ports\ProjectionRepository;
use FlexCrm\Modules\DynamicProcesses\Application\Projection\Ports\SmartProcessQueryRepository;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessEvents;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessQuota;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessRepository;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\VerticalBlueprintRepository;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Services\SmartProcessRegistry;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Services\VerticalSmartProcessRegistry;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\Services\IndexBackfillHandler;
use FlexCrm\Modules\DynamicProcesses\Contracts\CustomFieldValidatorPort;
use FlexCrm\Modules\DynamicProcesses\Contracts\SmartProcessRegistryPort;
use FlexCrm\Modules\DynamicProcesses\Contracts\VerticalSmartProcessRegistryPort;
use FlexCrm\Modules\DynamicProcesses\Domain\Schema\CustomFieldValidator;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Repositories\OutboxSmartProcessEvents;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Access\Repositories\PgSmartProcessQuota;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Repositories\PgSmartProcessRepository;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Repositories\PgVerticalBlueprintRepository;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Projection\Repositories\PgProjectionRepository;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Projection\Repositories\PgSmartProcessQueryRepository;
use Illuminate\Support\ServiceProvider;

final class SmartProcessesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            SmartProcessRegistryPort::class => SmartProcessRegistry::class,
            VerticalSmartProcessRegistryPort::class => VerticalSmartProcessRegistry::class,
            CustomFieldValidatorPort::class => CustomFieldValidator::class,
            SmartProcessRepository::class => PgSmartProcessRepository::class,
            VerticalBlueprintRepository::class => PgVerticalBlueprintRepository::class,
            ProjectionRepository::class => PgProjectionRepository::class,
            SmartProcessQueryRepository::class => PgSmartProcessQueryRepository::class,
            SmartProcessQuota::class => PgSmartProcessQuota::class,
            SmartProcessEvents::class => OutboxSmartProcessEvents::class,
        ] as $port => $adapter) {
            $this->app->bind($port, $adapter);
        }
        $this->app->tag(IndexBackfillHandler::class, 'crm.tasks.wakeup_handlers');
    }

    public function boot(TenantSqlGuard $tenant, SqlGuardChain $sql): void
    {
        foreach (['tenant', 'tenant_http', 'tenant_queue'] as $name) {
            foreach (['proc_field_schemas', 'proc_field_defs', 'proc_custom_entities', 'proc_entity_stages',
                'proc_records', 'proc_idx_text', 'proc_idx_num', 'proc_idx_ts', 'proc_idx_uuid'] as $table) {
                $tenant->register($name, 'tasks', $table, 'company_id');
            }
            $sql->protectState($name, 'tasks.proc_records', ['stage_id']);
        }
    }
}
