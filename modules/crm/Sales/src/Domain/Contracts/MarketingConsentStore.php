<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contracts;

/**
 * Pure role contract for `sales.marketing_consents` and `sales.marketing_suppressions`.
 *
 * @phpstan-type MarketingConsentRecord array<string, mixed>
 */
interface MarketingConsentStore
{
    /**
     * @return MarketingConsentRecord
     */
    #[\NoDiscard]
    public function recordConsent(
        string $companyId,
        string $contactId,
        string $channel,
        string $status,
        string $legalBasis,
    ): array;

    #[\NoDiscard]
    public function isSuppressed(string $companyId, string $contactId, string $channel): bool;
}
