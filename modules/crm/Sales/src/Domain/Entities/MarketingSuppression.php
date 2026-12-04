<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Marketing suppression list entry (`sales.marketing_suppressions`).
 */
final readonly class MarketingSuppression
{
    public function __construct(
        public string $companyId,
        public string $recipientId,
        public string $listId,
        public string $reason,
        public string $liftMode,
    ) {
        if (! in_array($reason, ['unsubscribe', 'hard_bounce', 'complaint'], true)) {
            throw SalesProblems::invalidInput('Invalid marketing suppression reason.');
        }

        $expectedLiftMode = $reason === 'unsubscribe' ? 'resubscribe' : 'manual_only';
        if ($liftMode !== $expectedLiftMode) {
            throw SalesProblems::invalidInput('Marketing suppression lift_mode does not match reason.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        return new self(
            companyId: (string) $row['company_id'],
            recipientId: (string) $row['recipient_id'],
            listId: (string) $row['list_id'],
            reason: (string) $row['reason'],
            liftMode: (string) $row['lift_mode'],
        );
    }
}
