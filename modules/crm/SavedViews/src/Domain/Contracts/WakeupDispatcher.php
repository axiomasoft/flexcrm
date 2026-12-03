<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use FlexCrm\Modules\SavedViews\Domain\ValueObjects\WakeupIntent;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Universal platform wakeup dispatcher (zero Tasks coupling, zero PG LISTEN/NOTIFY).
 */
interface WakeupDispatcher
{
    #[\NoDiscard]
    public function dispatch(
        WakeupIntent $intent,
        OperationContext $ctx,
        ?ConnectionInterface $db = null,
    ): string;

    /**
     * @param list<WakeupIntent> $intents
     * @return list<string>
     */
    #[\NoDiscard]
    public function dispatchBatch(
        array $intents,
        OperationContext $ctx,
        ?ConnectionInterface $db = null,
    ): array;

    /**
     * @return array{dispatched: int, next_cursor: ?string}
     */
    #[\NoDiscard]
    public function dispatchFromCursor(
        string $streamKey,
        ?string $cursor,
        int $batchSize,
        OperationContext $ctx,
        ?ConnectionInterface $db = null,
    ): array;
}
