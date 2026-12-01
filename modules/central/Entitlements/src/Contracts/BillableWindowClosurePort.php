<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Contracts;

use DateTimeImmutable;

interface BillableWindowClosurePort
{
    /**
     * Seals a native Tariffler window for the selected billing destination.
     *
     * @return array{payload_jcs: string, signature_ed25519: string}|null Pending windows return null.
     */
    public function close(
        string $spaceId,
        string $windowId,
        string $installationRef,
        string $sellerRef,
        string $environment,
        string $sourceRef,
        DateTimeImmutable $now,
        ?int $generation = null,
    ): ?array;
}
