<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit;

use FlexCrm\Modules\Audit\Application\Actions\{ExportComplianceBundleAction, RecordAuditEventAction};
use FlexCrm\Modules\Audit\Application\Queries\{QueryAuditEventsQuery, VerifyMerkleProofQuery};
use FlexCrm\Modules\Audit\Domain\AuditPermissionCatalogContributor;
use FlexCrm\Modules\Audit\Infrastructure\EventsAuditServiceProvider;
use FlexCrm\Modules\Audit\Infrastructure\Transport\AuditIngestor;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookOutboxConsumer;
use FlexCMS\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\CellModuleManifest;

final readonly class AuditModuleManifest implements CellModuleManifest
{
    public function moduleSlug(): string
    {
        return 'audit';
    }

    public function cellId(): string
    {
        return 'feed';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-audit';
    }

    public function ownedSchemas(): array
    {
        return ['audit'];
    }

    public function operationClasses(): array
    {
        return [
            QueryAuditEventsQuery::class,
            VerifyMerkleProofQuery::class,
            RecordAuditEventAction::class,
            ExportComplianceBundleAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [
            new ConsumerRegistration('audit.log_ingestor', 'audit.event.recorded.v1', AuditIngestor::class, 50, true),
            new ConsumerRegistration('audit.webhook_delivery', 'feed.post.published.v1', OutboundWebhookOutboxConsumer::class, 50, true),
        ];
    }

    public function serviceProviderClass(): ?string
    {
        return EventsAuditServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [AuditPermissionCatalogContributor::class];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
