<?php

declare(strict_types=1);

namespace FlexCrm\Sdk;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;

/**
 * Canonical contract for out-of-process / separate-DB federated applications integrated under
 * the single unified FlexCRM Digital Office shell (`ADR-N24`):
 *  - `first_party_sibling`: our own separate-DB products such as `iFina` (slug `aifina`, slot `app:accounting`) or `FlexCMS`;
 *  - `verified_partner`: future external 3rd-party marketplace apps.
 *
 * ZERO direct access to `acc_<hex>` PostgreSQL database; interacts exclusively via AppPlacements,
 * OAuth 2.1 / Signed Wire delegation, Transactional Outbox / Cursor sync, and pinned-schema MCP federation.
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
     * `'first_party_sibling'` or `'verified_partner'`.
     */
    public function trustTier(): string;

    /**
     * Commercial tariff slot key (e.g. `app:accounting`).
     */
    public function tariffSlot(): string;

    public function requiresPersonalAppSeat(): bool;

    public function permissions(): ?PermissionCatalogContributor;

    public function settings(): ?ModuleSettingsContributor;

    /**
     * Federated entity types (`aifina.invoice`, `aifina.act`, `aifina.ledger_entry`) mapped via `EntityRef`.
     *
     * @return list<EntityTypeDescriptor>
     */
    public function federatedEntities(): array;

    /**
     * Unified shell UI placements (tabs on Deals/Counterparties/KS-2, navigation items, board actions).
     *
     * @return list<AppPlacementDescriptor>
     */
    public function placements(): array;

    /**
     * Pinned SHA-256 hashes (`jcs-sha256-v1:...`) of federated remote MCP tool descriptors.
     *
     * @return array<string, string> Map of `mcp_tool_name => schema_jcs_sha256`
     */
    public function pinnedMcpTools(): array;
}
