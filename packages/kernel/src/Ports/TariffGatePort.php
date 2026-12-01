<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Ports;

use RuntimeException;

/**
 * Pure entitlement and quota gate port with zero floating-point numeric limits.
 *
 * @deprecated Use \FlexChassis\Kernel\Entitlements\TariffGatePort instead.
 */
interface TariffGatePort
{
    public function hasFeature(string $accountId, string $featureKey): bool;

    /**
     * @throws RuntimeException When the requested feature is disabled or entitlements cannot be verified.
     */
    public function requireFeature(string $accountId, string $featureKey): void;

    /**
     * Returns the configured non-negative exact decimal string limit, or null when unlimited.
     */
    public function limitFor(string $accountId, string $quotaKey): ?string;
}
