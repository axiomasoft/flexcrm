<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Infrastructure\Providers;

use FlexChassis\Runtime\SqlGuardChain;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\SmartProcesses\Application\Projection\Ports\ProjectionRepository;
use FlexCrm\Modules\SmartProcesses\Application\Projection\Ports\SmartProcessQueryRepository;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\SmartProcessEvents;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\SmartProcessQuota;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\SmartProcessRepository;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\VerticalBlueprintRepository;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Services\SmartProcessRegistry;
use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Services\VerticalSmartProcessRegistry;
use FlexCrm\Modules\SmartProcesses\Application\Wakeups\Services\IndexBackfillHandler;
use FlexCrm\Modules\SmartProcesses\Contracts\CustomFieldValidator as CustomFieldValidatorApi;
use FlexCrm\Modules\SmartProcesses\Contracts\SmartProcessRegistry as SmartProcessRegistryApi;
use FlexCrm\Modules\SmartProcesses\Contracts\VerticalSmartProcessRegistry as VerticalSmartProcessRegistryApi;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\CustomFieldValidator;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\Repositories\OutboxSmartProcessEvents;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Access\Repositories\PgSmartProcessQuota;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\Repositories\PgSmartProcessRepository;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\Repositories\PgVerticalBlueprintRepository;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Projection\Repositories\PgProjectionRepository;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Projection\Repositories\PgSmartProcessQueryRepository;
use Illuminate\Support\ServiceProvider;

final class SmartProcessesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            SmartProcessRegistryApi::class => SmartProcessRegistry::class,
            VerticalSmartProcessRegistryApi::class => VerticalSmartProcessRegistry::class,
            CustomFieldValidatorApi::class => CustomFieldValidator::class,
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
