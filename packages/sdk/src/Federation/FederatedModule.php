<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Federation;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\FederatedModuleContract;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;

/**
 * Canonical Ring 1 role contract for out-of-process separate-database federated applications
 * (`first_party_sibling` and `verified_partner`, ADR-N24 / CF-22).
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
