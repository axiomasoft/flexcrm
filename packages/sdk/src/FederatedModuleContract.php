<?php

declare(strict_types=1);

namespace FlexCrm\Sdk;

/**
 * Canonical seam for out-of-process, separate-database federated applications integrated under
 * the unified FlexCRM shell (`ADR-N24`, `CF-22`):
 *  - `first_party_sibling`: own separate-database products (e.g. `iFina`, slug `aifina`, slot `app:accounting`);
 *  - `verified_partner`: future third-party marketplace applications.
 *
 * Federated apps never touch tenant databases directly; they interact only through placements,
 * delegated signed Wire calls, outbox/cursor sync and pinned-schema MCP federation.
 *
 * Narrow return types referencing `E2.2` contributor/descriptor contracts are refined in `E2.2`.
 */
interface FederatedModuleContract
{
    /**
     * Canonical technical slug (e.g. `aifina`).
     */
    public function appSlug(): string;

    /**
     * Human-facing product brand name (e.g. `iFina`).
     */
    public function displayName(): string;

    /**
     * `first_party_sibling` or `verified_partner`.
     */
    public function trustTier(): string;

    /**
     * Commercial tariff slot key (e.g. `app:accounting`).
     */
    public function tariffSlot(): string;

    public function requiresPersonalAppSeat(): bool;

    /**
     * Permission catalog contributor (typed to `PermissionCatalogContributor` in `E2.2`).
     */
    public function permissions(): ?object;

    /**
     * Settings contributor (typed to `ModuleSettingsContributor` in `E2.2`).
     */
    public function settings(): ?object;

    /**
     * Federated entity type descriptors mapped via `EntityRef`.
     *
     * @return list<object>
     */
    public function federatedEntities(): array;

    /**
     * Unified shell UI placements (`AppPlacementDescriptor` list in `E2.2`).
     *
     * @return list<object>
     */
    public function placements(): array;

    /**
     * Pinned SHA-256 hashes (`jcs-sha256-v1:...`) of federated remote MCP tool descriptors.
     *
     * @return array<string, string> Map of `mcp_tool_name => schema_jcs_sha256`
     */
    public function pinnedMcpTools(): array;
}
