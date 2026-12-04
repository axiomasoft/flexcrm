<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost;

use FlexCrm\Modules\VerticalHost\Application\Actions\DisableAppAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\InstallAppAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssuePartnerOAuthTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssueSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RedeemSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RevokeSiblingSessionsAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RotateExternalWebhookSecretAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\StartOffboardExportAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\UpgradeAppAction;
use FlexCrm\Modules\VerticalHost\Application\Queries\ListInstalledAppsQuery;
use FlexCrm\Modules\VerticalHost\Application\Queries\ResolveExternalEntityLinksQuery;
use FlexCrm\Modules\VerticalHost\Application\Queries\ResolvePlacementsQuery;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaEntityAuthorityAdapter;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaOutboxDispatcher;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaReconciliationConsumer;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\VerticalHostPermissionCatalog;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalHostServiceProvider;
use FlexCrm\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\ModuleManifest;

final readonly class VerticalHostModule implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'vertical-host';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-vertical-host';
    }

    public function ownedSchemas(): array
    {
        return ['mod'];
    }

    public function operationClasses(): array
    {
        return [
            InstallAppAction::class,
            UpgradeAppAction::class,
            DisableAppAction::class,
            StartOffboardExportAction::class,
            IssueSiblingLaunchTokenAction::class,
            RedeemSiblingLaunchTokenAction::class,
            RevokeSiblingSessionsAction::class,
            ListInstalledAppsQuery::class,
            ResolvePlacementsQuery::class,
            ResolveExternalEntityLinksQuery::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [
            new ConsumerRegistration(
                consumerName: 'vertical_host.aifina_finance_document_ready',
                eventType: 'core.finance.document_ready.v1',
                handlerClass: AiFinaOutboxDispatcher::class,
                maxBatchSize: 50,
                orderedByAggregate: true,
            ),
            new ConsumerRegistration(
                consumerName: 'vertical_host.aifina_subledger_journal_ready',
                eventType: 'billing.subledger.journal_ready.v1',
                handlerClass: AiFinaOutboxDispatcher::class,
                maxBatchSize: 50,
                orderedByAggregate: true,
            ),
            new ConsumerRegistration(
                consumerName: 'vertical_host.aifina_posting_confirmed',
                eventType: 'aifina.posting.confirmed.v1',
                handlerClass: AiFinaReconciliationConsumer::class,
                maxBatchSize: 50,
                orderedByAggregate: true,
            ),
            new ConsumerRegistration(
                consumerName: 'vertical_host.aifina_payment_reconciled',
                eventType: 'aifina.payment.reconciled.v1',
                handlerClass: AiFinaReconciliationConsumer::class,
                maxBatchSize: 50,
                orderedByAggregate: true,
            ),
            new ConsumerRegistration(
                consumerName: 'vertical_host.aifina_reconciliation_discrepancy',
                eventType: 'aifina.reconciliation.discrepancy.v1',
                handlerClass: AiFinaReconciliationConsumer::class,
                maxBatchSize: 50,
                orderedByAggregate: true,
            ),
        ];
    }

    /**
     * @return list<class-string>
     */
    public function federatedModules(): array
    {
        return [AiFinaFederatedModule::class];
    }

    /**
     * @return list<class-string>
     */
    public function entityAuthorityAdapters(): array
    {
        return [AiFinaEntityAuthorityAdapter::class];
    }

    public function serviceProviderClass(): ?string
    {
        return VerticalHostServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [VerticalHostPermissionCatalog::class];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }

    /**
     * External app Tier 3B operations (`E9.5`).
     *
     * @return list<class-string>
     */
    public function externalAppOperations(): array
    {
        return [
            IssuePartnerOAuthTokenAction::class,
            RotateExternalWebhookSecretAction::class,
        ];
    }
}
