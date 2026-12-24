<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Providers;

use FlexChassis\Runtime\SqlGuardChain;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Sales\Application\Actions\ReadQualificationAction;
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
use FlexCrm\Modules\Sales\Contracts\QuoteSync;
use FlexCrm\Modules\Sales\Contracts\StageTransitionGuard;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmAccessPipeline;
use FlexCrm\Modules\Sales\Infrastructure\Outbox\OutboxSalesEventPublisher;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgConversionRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgDealItemsRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgLeadModeRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgRelationRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgSalesRecordRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\ReadQualificationRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\SalesSavedViewEntityExecutor;
use FlexCrm\Modules\Sales\Infrastructure\StateMachine\GuardedSalesStateMachine;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Infrastructure\SavedViewsModuleManifest;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

final class CrmSalesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            StageTransitionGuard::class => MoveSalesStageAction::class,
            QuoteSync::class => SyncDealQuoteService::class,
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
        $this->app->singleton(ReadQualificationRepository::class);
        $this->app->singleton(ReadQualificationAction::class);
        $this->app->singleton(
            SalesSavedViewEntityExecutor::class,
            static fn (Application $c): SalesSavedViewEntityExecutor => new SalesSavedViewEntityExecutor(
                static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant'),
            ),
        );
        $this->app->tag([SalesSavedViewEntityExecutor::class], SavedViewsModuleManifest::EXECUTORS_TAG);
        $this->app->when(PrepareConversionCounterparties::class)->needs(AccessPipeline::class)->give(CrmAccessPipeline::class);
    }

    public function boot(TenantSqlGuard $tenant, SqlGuardChain $guards): void
    {
        $this->protectSalesStates($guards);
        $this->registerSqlGuards($tenant);
        if ($this->app->bound(InMemoryEntityFieldCatalog::class)) {
            SalesSavedViewEntityExecutor::registerCatalog($this->app->make(InMemoryEntityFieldCatalog::class));
        }
        $this->loadRoutesFrom(__DIR__.'/../../Application/Stage/sales-routes.php');
    }

    private function protectSalesStates(SqlGuardChain $guards): void
    {
        foreach (SalesEntity::cases() as $entity) {
            $guards->protectState('tenant', $entity->table(), ['status', 'stage_id', 'pipeline_id']);
            $guards->protectState('tenant', 'sales.'.$entity->value.'s', ['status', 'stage_id', 'pipeline_id']);
        }
    }

    private function registerSqlGuards(TenantSqlGuard $tenant): void
    {
        foreach ([
            'crm_requests', 'crm_leads', 'crm_deals', 'crm_deal_contacts', 'crm_deal_quotes', 'crm_deal_items',
            'crm_stage_history', 'crm_relation_defs', 'crm_relations',
        ] as $table) {
            $tenant->register('tenant', 'crm', $table, 'company_id');
        }
        foreach ([
            'settings', 'idempotency_keys', 'sources', 'lost_reasons', 'pipelines', 'stages',
            'companies', 'company_requisites', 'company_bank_accounts', 'contacts', 'contact_company',
            'contact_channels', 'duplicate_candidates', 'merge_audit', 'requests', 'leads', 'deals',
            'deal_contacts', 'deal_quotes', 'deal_items', 'stage_history', 'relation_defs', 'relations',
            'conversations',
        ] as $table) {
            $tenant->register('tenant', 'sales', $table, 'company_id');
        }
    }
}
