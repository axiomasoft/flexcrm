<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts;

/**
 * Supplies verified, read-only vertical navigation items for the active AccessProof context.
 * Implementations must enforce installation, company, personal seat, tariff feature,
 * capability, and adapter version compatibility, returning [] on any denial or mismatch.
 */
interface ShellNavigationExtensionPort
{
    /**
     * @return list<array<string, mixed>>
     */
    public function navigationEntries(AccessProof $proof): array;
}
