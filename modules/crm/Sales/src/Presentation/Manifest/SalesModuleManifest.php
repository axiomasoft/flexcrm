<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Manifest;

use FlexCrm\Sdk\Access\PermissionScopes;
use FlexCrm\Modules\Sales\Application\Actions\{ConvertLeadAction, CreateDealAction, CreateLeadAction, CreateRequestAction, FinalizeDealWonAction, IngestOmnichannelConversationAction, LinkSalesEntitiesAction, LogActivityAction, MergeSalesEntitiesAction, MoveDealStageAction, QualifyRequestAction, ReceiveSiteRequestAction, RecordMarketingConsentAction, SyncDealQuoteSnapshotAction, UpdateDealAction, UpsertCompanyAction, UpsertContactAction};
use FlexCrm\Modules\Sales\Application\Queries\{FindDuplicateCounterpartiesQuery, GetPipelineAnalyticsQuery, GetSalesEntityCardQuery, ListPipelinesQuery, ListTimelineQuery, SearchCounterpartiesQuery, SearchDealsQuery, SearchLeadsQuery, SearchRequestsQuery};
use Flex\Sdk\Access\{PermissionCatalogContributor, PermissionDefinition};
use Flex\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\CellModuleManifest;
use FlexCrm\Sdk\Settings\{ModuleSettingsContributor, SettingDefinition, SettingsScopeLevel};

final readonly class SalesModuleManifest implements CellModuleManifest, PermissionCatalogContributor, ModuleSettingsContributor
{
    public function moduleSlug(): string { return 'sales'; }
    public function cellId(): string { return 'crm'; }
    public function composerPackage(): string { return 'flexcrm/mod-sales'; }
    public function ownedSchemas(): array { return ['sales']; }
    public function serviceProviderClass(): ?string { return null; }
    public function entityTypeContributors(): array { return []; }
    public function permissionCatalogContributors(): array { return [self::class]; }
    public function settingsContributors(): array { return [self::class]; }
    public function placements(): array { return []; }
    public function rolePresetGrants(): array { return []; }

    public function operationClasses(): array
    {
        return [
            GetSalesEntityCardQuery::class, SearchCounterpartiesQuery::class, SearchRequestsQuery::class,
            SearchLeadsQuery::class, SearchDealsQuery::class, ListPipelinesQuery::class,
            ListTimelineQuery::class, FindDuplicateCounterpartiesQuery::class, GetPipelineAnalyticsQuery::class,
            CreateRequestAction::class, QualifyRequestAction::class, CreateLeadAction::class,
            UpsertCompanyAction::class, UpsertContactAction::class, CreateDealAction::class,
            UpdateDealAction::class, MoveDealStageAction::class, LogActivityAction::class,
            LinkSalesEntitiesAction::class, IngestOmnichannelConversationAction::class,
            ConvertLeadAction::class, RecordMarketingConsentAction::class, MergeSalesEntitiesAction::class,
            ReceiveSiteRequestAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [
            new ConsumerRegistration('sales.quote_snapshot_sync', 'commerce.quote.synced.v1', SyncDealQuoteSnapshotAction::class, 50, true),
            new ConsumerRegistration('sales.deal_won_finalize', 'workflows.execution.completed.v1', FinalizeDealWonAction::class, 50, true),
        ];
    }

    public function permissionMetadata(): array
    {
        $metadata = [
            'sales.campaign_attribution.view' => ['legacy_aliases' => ['sales.campaign.attribution.view']],
        ];
        foreach (['company.edit', 'contact.edit', 'deal.view', 'deal.create', 'deal.edit', 'deal.move_stage',
            'conversation.edit', 'lead.create', 'pipeline.manage'] as $name) {
            $metadata['sales.'.$name] = ['legacy_aliases' => ['crm.'.$name]];
        }

        return $metadata;
    }

    public function permissions(): array
    {
        return array_map(
            static fn (array $p): PermissionDefinition => new PermissionDefinition($p[0], 'sales', $p[1], $p[1], supportedScopes: PermissionScopes::WORKSPACE),
            [
                ['sales.entity.view', 'View Sales entities'], ['sales.entity.edit', 'Edit Sales entities'],
                ['sales.entity.merge', 'Merge duplicate Sales counterparties'], ['sales.request.view', 'View Sales requests'],
                ['sales.request.create', 'Create Sales requests'], ['sales.request.edit', 'Qualify Sales requests'],
                ['sales.lead.view', 'View Sales leads'], ['sales.lead.create', 'Create Sales leads'],
                ['sales.lead.convert', 'Convert Sales leads'], ['sales.company.edit', 'Upsert Sales companies'],
                ['sales.contact.edit', 'Upsert Sales contacts'], ['sales.deal.view', 'View Sales deals'],
                ['sales.deal.create', 'Create Sales deals'], ['sales.deal.edit', 'Edit Sales deals'],
                ['sales.deal.move_stage', 'Move Sales deal stages'], ['sales.pipeline.view', 'View Sales pipelines'],
                ['sales.pipeline.manage', 'Manage Sales pipelines and lead mode'],
                ['sales.conversation.edit', 'Claim and convert Sales conversations'],
                ['sales.analytics.view', 'View Sales pipeline analytics'], ['sales.consent.manage', 'Manage marketing consents'],
                ['sales.consent.view', 'View marketing consent history'],
                ['sales.segment.view', 'View marketing segments'],
                ['sales.segment.manage', 'Create and update marketing segments'],
                ['sales.campaign.view', 'View marketing campaigns and deliveries'],
                ['sales.campaign_attribution.view', 'View marketing campaign attribution reports'],
                ['sales.campaign.manage', 'Create and update marketing campaigns'],
                ['sales.campaign.dispatch', 'Dispatch, pause, resume, cancel, and retry marketing campaigns'],
            ],
        );
    }

    public function settings(): array
    {
        return [
            new SettingDefinition(
                key: 'sales.pipeline.lead_mode',
                jsonSchema202012: ['type' => 'string', 'enum' => ['disabled', 'optional', 'mandatory']],
                defaultValue: 'optional',
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::USER,
            ),
        ];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
