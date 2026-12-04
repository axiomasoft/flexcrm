<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering;

use FlexCrm\Modules\AiMetering\Infrastructure\AiMeteringServiceProvider;
use FlexCrm\Sdk\ModuleManifest;

/**
 * Declarative `AiMetering` module manifest for the Control Plane cell (`ADR-N02`, `ADR-N08`, `ADR-N33`).
 */
final readonly class AiMeteringModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'ai-metering';
    }

    public function cellId(): string
    {
        return 'central';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-ai-metering';
    }

    public function ownedSchemas(): array
    {
        return ['ai_metering'];
    }

    public function operationClasses(): array
    {
        return [];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return AiMeteringServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }
}
