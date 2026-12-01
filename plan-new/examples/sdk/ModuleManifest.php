<?php

declare(strict_types=1);

namespace FlexCrm\Sdk;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;

/**
 * Single declarative registration contract for every 1st-party FlexCRM module.
 * Compiled at build time by `tools/bin/manifest-compile` into OPcache (`bootstrap/cache/flex_manifest.php`)
 * and `architecture/manifests/{modules,capabilities,data-ownership}.json` + `contracts/<cell>/*`.
 *
 * ZERO runtime Reflection, ZERO I/O inside manifest implementations.
 */
interface ModuleManifest
{
    /**
     * Canonical snake_case domain slug matching closed registry (e.g. `sales`, `tasks`, `files`, `messenger`).
     */
    public function moduleId(): string;

    /**
     * Owning macro-cell (`central`, `crm`, `files`, `messenger`, `feed`, `ai`).
     */
    public function cell(): string;

    /**
     * Exclusive PostgreSQL 19 schemas owned by this module (1 schema = 1 owner).
     *
     * @return list<string>
     */
    public function ownedSchemas(): array;

    /**
     * Explicit list of executable scenario classes (`*Action::class` and `*Query::class`)
     * annotated with `#[Operation]` and transport exposure attributes.
     *
     * @return list<class-string>
     */
    public function operations(): array;

    /**
     * DI ServiceProvider class (`<= 80 LOC`, pure interface-to-adapter bindings).
     *
     * @return class-string
     */
    public function serviceProvider(): string;

    public function permissions(): ?PermissionCatalogContributor;

    public function settings(): ?ModuleSettingsContributor;

    public function entities(): ?EntityTypeContributor;

    /**
     * Outbox event consumers owned by this module (`FencedConsumer` registrations).
     *
     * @return list<ConsumerRegistration>
     */
    public function consumers(): array;

    /**
     * Declarative UI surface slots (`AppPlacements`) contributed by this module.
     *
     * @return list<AppPlacementDescriptor>
     */
    public function placements(): array;
}
