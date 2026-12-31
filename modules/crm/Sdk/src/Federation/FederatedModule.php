<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Federation;

use FlexCMS\Sdk\Access\PermissionCatalogContributor;
use FlexCMS\Sdk\Entity\EntityTypeDescriptor;
use FlexCMS\Sdk\Placements\AppPlacementDescriptor;
use FlexCMS\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\FederatedModuleContract;

/**
 * Canonical Ring 1 role contract for out-of-process separate-database federated applications
 * (`first_party_sibling` and `verified_partner`).
 */
interface FederatedModule extends FederatedModuleContract
{
    public function permissions(): ?PermissionCatalogContributor;

    public function settings(): ?ModuleSettingsContributor;

    /**
     * @return list<EntityTypeDescriptor>
     */
    public function federatedEntities(): array;

    /**
     * @return list<AppPlacementDescriptor>
     */
    public function placements(): array;

    /**
     * @return array<string, string>
     */
    public function pinnedMcpTools(): array;
}
