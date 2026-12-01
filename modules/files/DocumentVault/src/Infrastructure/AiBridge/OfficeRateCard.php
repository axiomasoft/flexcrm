<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use ControLLM\Contracts\Data\RateCardSnapshot;

interface OfficeRateCard
{
    /** Verify the signature against the pinned issuer and bind the card to the actual provider/model connection. */
    public function verifiedSnapshot(OfficePrincipal $principal, string $connection): RateCardSnapshot;
}
