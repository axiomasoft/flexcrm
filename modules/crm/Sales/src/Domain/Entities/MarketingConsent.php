<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Contact marketing consent record (`sales.marketing_consents`, 152-FZ / advertising compliance).
 */
final readonly class MarketingConsent
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $contactId,
        public string $channel,
        public string $status,
        public string $legalBasis,
        public ?string $recordedAt = null,
    ) {
        if (! in_array($channel, ['email', 'sms', 'messenger', 'voice'], true)) {
            throw SalesProblems::invalidInput('MarketingConsent channel must be email, sms, messenger, or voice.');
        }

        if (! in_array($status, ['granted', 'revoked'], true)) {
            throw SalesProblems::invalidInput('MarketingConsent status must be granted or revoked.');
        }

        if (trim($legalBasis) === '') {
            throw SalesProblems::invalidInput('MarketingConsent legal_basis must not be empty.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        return new self(
            id: (string) ($row['id'] ?? ''),
            companyId: (string) $row['company_id'],
            contactId: (string) ($row['contact_id'] ?? $row['recipient_id']),
            channel: (string) $row['channel'],
            status: (string) $row['status'],
            legalBasis: (string) ($row['legal_basis'] ?? 'explicit_consent'),
            recordedAt: isset($row['recorded_at']) && is_string($row['recorded_at']) ? $row['recorded_at'] : null,
        );
    }
}
