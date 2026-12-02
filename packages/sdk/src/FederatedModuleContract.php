<?php

declare(strict_types=1);

namespace FlexCrm\Sdk;

use FlexCrm\Sdk\Operations\OperationDescriptor;

/**
 * Canonical seam for out-of-process, separate-database federated applications integrated under
 * the unified FlexCRM shell (`ADR-N24`, `CF-22`):
 *  - `first_party_sibling`: own separate-database products (e.g. `iFina`, slug `aifina`, slot `app:accounting`);
 *  - `verified_partner`: future third-party marketplace applications.
 *
 * Federated apps never touch tenant databases directly; they interact only through placements,
 * delegated signed Wire calls, outbox/cursor sync and pinned-schema MCP federation.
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
    public function brandName(): string;

    /**
     * `first_party_sibling` or `verified_partner`.
     */
    public function trustTier(): string;

    /**
     * Commercial tariff slot (e.g. `app:accounting`).
     */
    public function requiredAppSlot(): string;

    /**
     * Host configuration key that resolves the remote base URL at the composition root.
     */
    public function remoteBaseUrlConfigKey(): string;

    /**
     * Operations served remotely by the federated application.
     *
     * @return list<OperationDescriptor>
     */
    public function federatedOperations(): array;
}
