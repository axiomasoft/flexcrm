<?php

declare(strict_types=1);

namespace FlexCrm\Sdk;

/**
 * Canonical seam for out-of-process, separate-database federated applications integrated under
 * the unified FlexCRM shell.
 */
interface FederatedModuleContract
{
    public function appSlug(): string;

    public function displayName(): string;

    public function trustTier(): string;

    public function tariffSlot(): string;

    public function requiresPersonalAppSeat(): bool;

    public function permissions(): ?object;

    public function settings(): ?object;

    /**
     * @return list<object>
     */
    public function federatedEntities(): array;

    /**
     * @return list<object>
     */
    public function placements(): array;

    /**
     * @return array<string, string>
     */
    public function pinnedMcpTools(): array;
}
