<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Providers;

use FlexChassis\Runtime\SqlGuardChain;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Access\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Sales\Application\Deal\Ports\DealItemsRepository;
use FlexCrm\Modules\Sales\Application\Deal\Services\SyncDealQuoteService;
use FlexCrm\Modules\Sales\Application\Lead\Ports\LeadModeRepository;
use FlexCrm\Modules\Sales\Application\Relation\Ports\RelationRepository;
use FlexCrm\Modules\Sales\Application\Request\Ports\ConversionRepository;
use FlexCrm\Modules\Sales\Application\Request\Services\PrepareConversionCounterparties;
use FlexCrm\Modules\Sales\Application\Stage\Actions\MoveSalesStageAction;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesStateMachine;
use FlexCrm\Modules\Sales\Contracts\QuoteSyncPort;
use FlexCrm\Modules\Sales\Contracts\StageTransitionPort;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmAccessPipeline;
use FlexCrm\Modules\Sales\Infrastructure\Outbox\OutboxSalesEventPublisher;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgConversionRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgDealItemsRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgLeadModeRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgRelationRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgSalesRecordRepository;
use FlexCrm\Modules\Sales\Infrastructure\StateMachine\GuardedSalesStateMachine;
use Illuminate\Support\ServiceProvider;

final class CrmSalesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            StageTransitionPort::class => MoveSalesStageAction::class,
            QuoteSyncPort::class => SyncDealQuoteService::class,
            SalesRecordRepository::class => PgSalesRecordRepository::class,
            SalesStateMachine::class => GuardedSalesStateMachine::class,
            SalesEventPublisher::class => OutboxSalesEventPublisher::class,
            ConversionRepository::class => PgConversionRepository::class,
            LeadModeRepository::class => PgLeadModeRepository::class,
            DealItemsRepository::class => PgDealItemsRepository::class,
            RelationRepository::class => PgRelationRepository::class,
        ] as $port => $adapter) {
            $this->app->bind($port, $adapter);
        }
        $this->app->when(PrepareConversionCounterparties::class)->needs(AccessPipelinePort::class)->give(CrmAccessPipeline::class);
    }

    public function boot(TenantSqlGuard $tenant, SqlGuardChain $guards): void
    {
        foreach (SalesEntity::cases() as $entity) {
            $guards->protectState('tenant', $entity->table(), ['status', 'stage_id', 'pipeline_id']);
        }
        foreach ([
            'crm_requests', 'crm_leads', 'crm_deals', 'crm_deal_contacts', 'crm_deal_quotes', 'crm_deal_items',
            'crm_stage_history', 'crm_relation_defs', 'crm_relations',
        ] as $table) {
            $tenant->register('tenant', 'crm', $table, 'company_id');
        }
        $this->loadRoutesFrom(__DIR__.'/../../Application/Stage/sales-routes.php');
    }
}
