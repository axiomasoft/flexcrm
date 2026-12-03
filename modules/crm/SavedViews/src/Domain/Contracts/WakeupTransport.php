<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use FlexCrm\Modules\SavedViews\Domain\ValueObjects\WakeupIntent;

/**
 * Non-PG-LISTEN/NOTIFY transport sink for wakeup scheduling and cursor polling (Redis Streams / Reverb / Outbox).
 */
interface WakeupTransport
{
    public function publish(
        WakeupIntent $intent,
        string $accountId,
        string $companyId,
        string $dispatchId,
    ): void;

    /**
     * @return array{
     *   items: list<array{dispatch_id: string, company_id: string, intent: WakeupIntent}>,
     *   next_cursor: ?string
     * }
     */
    public function readBatch(string $streamKey, ?string $cursor, int $batchSize): array;
}
