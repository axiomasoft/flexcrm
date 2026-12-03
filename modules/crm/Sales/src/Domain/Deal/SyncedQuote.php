<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Deal;

use InvalidArgumentException;

final readonly class SyncedQuote
{
    /** @param list<array<string, mixed>> $items */
    public function __construct(
        public string $id,
        public string $kind,
        public string $status,
        public int $version,
        public string $currency,
        public int $totalMinor,
        public array $items,
        public string $discountType = 'none',
        public int $discountBps = 0,
        public int $discountMinor = 0,
        public ?string $number = null,
        public ?string $validUntil = null,
    ) {
        if (!in_array($kind, ['quote_request', 'staged_quote', 'negotiated_quote'], true) || $version < 1
            || $totalMinor < 0 || trim($status) === ''
            || ($kind === 'negotiated_quote' && !in_array($status, [
                'sent', 'renegotiation_requested', 'converted', 'expired', 'rejected', 'superseded',
            ], true))) {
            throw new InvalidArgumentException('Invalid Commerz quote snapshot.');
        }
    }
}
