<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

/**
 * Result of idempotently acknowledging an Account 62 batch cursor via `AiFinaExportPort::ackAccount62Cursor()`.
 */
final readonly class AiFinaCursorAckResult
{
    public function __construct(
        public string $accountId,
        public string $companyId,
        public string $streamCode,
        public int $ackedCursorSeq,
        public string $ackOperationId,
        public string $batchReceiptSha256,
        public int $transitionedCount,
        public bool $idempotentReplay,
    ) {}
}
