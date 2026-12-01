<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Contracts;

interface FinancialAdmissionPort
{
    /** @return array<string, mixed> Claims read at transaction level zero. */
    public function readClaims(): array;

    /** @return array<string, mixed> The latest adopted session, or an empty result if unavailable. */
    public function currentAnchor(
        string $installationRef,
        string $sellerRef,
        string $environment,
        ?string $intentOwnerNamespace,
    ): array;
}
