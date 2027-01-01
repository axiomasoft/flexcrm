<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Federation;

use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Entity\EntityTypeDescriptor;
use Flex\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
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
