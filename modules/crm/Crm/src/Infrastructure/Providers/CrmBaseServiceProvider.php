<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Crm\Application\Company\Actions\ChangeCrmRecordAction;
use FlexCrm\Modules\Crm\Application\Company\Actions\CreateCrmRecordAction;
use FlexCrm\Modules\Crm\Application\Company\Actions\ReadCrmRecordsAction;
use FlexCrm\Modules\Crm\Application\Company\Services\CrmRecordAccess;
use FlexCrm\Modules\Crm\Application\Duplicate\Services\DuplicateMatcher;
use FlexCrm\Modules\Crm\Application\Merge\Services\EntityMergeService;
use FlexCrm\Modules\Crm\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Crm\Contracts\DuplicateSearchRepository;
use FlexCrm\Modules\Crm\Contracts\DuplicateVisibility;
use FlexCrm\Modules\Crm\Contracts\EntityMergeRepository;
use FlexCrm\Modules\Crm\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Crm\Contracts\MergeEventPublisher;
use FlexCrm\Modules\Crm\Infrastructure\Access\AzGuardDuplicateVisibility;
use FlexCrm\Modules\Crm\Infrastructure\Access\CrmAccessPipeline;
use FlexCrm\Modules\Crm\Infrastructure\Persistence\Repositories\OutboxMergeEventPublisher;
use FlexCrm\Modules\Crm\Infrastructure\Persistence\Repositories\PgCrmRecordRepository;
use FlexCrm\Modules\Crm\Infrastructure\Persistence\Repositories\PgDuplicateSearchRepository;
use FlexCrm\Modules\Crm\Infrastructure\Persistence\Repositories\PgEntityMergeRepository;
use FlexCrm\Modules\Crm\Infrastructure\Persistence\Repositories\PgIdempotencyRepository;
use Illuminate\Foundation\Application;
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
        if ($this->app instanceof Application && !$this->app->routesAreCached()) {
            $this->loadRoutesFrom($this->app->basePath('routes/api_crm.php'));
        }
    }
}
