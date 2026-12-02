<?php

declare(strict_types=1);

namespace FlexCrm\Sdk;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;

/**
 * Single declarative registration contract for every first-party FlexCRM module (`ADR-N02`).
 *
 * Compiled at build time by the manifest compiler into the OPcache manifest and
 * `architecture/manifests/*.json`. Implementations perform ZERO runtime reflection and ZERO I/O:
 * every method returns constant, declarative data.
 */
interface ModuleManifest
{
    /**
     * Kebab-case module slug (e.g. `sales`, `smart-processes`).
     */
    public function moduleSlug(): string;

    /**
     * Owning macro-cell: `central|crm|files|messenger|feed|ai`.
     */
    public function cellId(): string;

    /**
     * Composer package name (`flexcrm/mod-<slug>` or `flexcrm/vertical-<slug>`).
     */
    public function composerPackage(): string;

    /**
     * PostgreSQL schemas exclusively owned by this module (one schema = one owner).
     *
     * @return list<string>
     */
    public function ownedSchemas(): array;

    /**
     * Scenario classes (`*Action` / `*Query`) carrying `#[Operation]` attributes.
     *
     * @return list<class-string>
     */
    public function operationClasses(): array;

    /**
     * Outbox event consumers contributed by this module.
     *
     * @return list<ConsumerRegistration>
     */
    public function eventConsumers(): array;

    /**
     * Optional host service provider class wired by the cell bootstrap, or null.
     *
     * @return class-string|null
     */
    public function serviceProviderClass(): ?string;

    /**
     * Entity type contributors registered in the AOT `EntityTypeRegistry` (`ADR-N11`).
     *
     * @return list<class-string<EntityTypeContributor>>
     */
    public function entityTypeContributors(): array;

    /**
     * Permission catalog contributors replacing the monolithic role catalog (`ADR-N17`).
     *
     * @return list<class-string<PermissionCatalogContributor>>
     */
    public function permissionCatalogContributors(): array;

    /**
     * Seven-level settings contributors (`ADR-N13`).
     *
     * @return list<class-string<ModuleSettingsContributor>>
     */
    public function settingsContributors(): array;

    /**
     * Declarative unified shell UI placements (`AppPlacements`, `ADR-N24`).
     *
     * @return list<AppPlacementDescriptor>
     */
    public function placements(): array;
}
