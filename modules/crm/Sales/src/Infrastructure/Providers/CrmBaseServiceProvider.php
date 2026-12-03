<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Access\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Sales\Application\Company\Actions\ChangeCrmRecordAction;
use FlexCrm\Modules\Sales\Application\Company\Actions\CreateCrmRecordAction;
use FlexCrm\Modules\Sales\Application\Company\Actions\ReadCrmRecordsAction;
use FlexCrm\Modules\Sales\Application\Company\Services\CrmRecordAccess;
use FlexCrm\Modules\Sales\Application\Duplicate\Services\DuplicateMatcher;
use FlexCrm\Modules\Sales\Application\Merge\Services\EntityMergeService;
use FlexCrm\Modules\Sales\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Sales\Contracts\DuplicateSearchRepository;
use FlexCrm\Modules\Sales\Contracts\DuplicateVisibility;
use FlexCrm\Modules\Sales\Contracts\EntityMergeRepository;
use FlexCrm\Modules\Sales\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Sales\Contracts\MergeEventPublisher;
use FlexCrm\Modules\Sales\Infrastructure\Access\AzGuardDuplicateVisibility;
use FlexCrm\Modules\Sales\Infrastructure\Access\CrmAccessPipeline;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\OutboxMergeEventPublisher;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgCrmRecordRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgDuplicateSearchRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgEntityMergeRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgIdempotencyRepository;
use Illuminate\Support\ServiceProvider;

final class CrmBaseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CrmRecordRepository::class, PgCrmRecordRepository::class);
        $this->app->bind(DuplicateSearchRepository::class, PgDuplicateSearchRepository::class);
        $this->app->bind(DuplicateVisibility::class, AzGuardDuplicateVisibility::class);
        $this->app->bind(EntityMergeRepository::class, PgEntityMergeRepository::class);
        $this->app->bind(IdempotencyRepository::class, PgIdempotencyRepository::class);
        $this->app->bind(MergeEventPublisher::class, OutboxMergeEventPublisher::class);
        $this->app->when([
            CrmRecordAccess::class, CreateCrmRecordAction::class, ChangeCrmRecordAction::class,
            ReadCrmRecordsAction::class, DuplicateMatcher::class, EntityMergeService::class,
        ])->needs(AccessPipelinePort::class)->give(CrmAccessPipeline::class);
    }

    public function boot(TenantSqlGuard $sql): void
    {
        foreach ([
            'crm_settings', 'crm_idempotency_keys', 'crm_sources', 'crm_lost_reasons', 'crm_pipelines',
            'crm_stages', 'crm_companies', 'crm_company_requisites', 'crm_company_bank_accounts', 'crm_contacts',
            'crm_contact_company', 'crm_contact_channels', 'crm_duplicate_candidates', 'crm_merge_audit',
        ] as $table) {
            $sql->register('tenant', 'crm', $table, 'company_id');
        }
        $this->loadRoutesFrom(__DIR__.'/../../Presentation/Http/Requests/routes.php');
    }
}
