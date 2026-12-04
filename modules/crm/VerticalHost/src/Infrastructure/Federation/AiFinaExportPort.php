<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

/**
 * N-1 preserved cursor export port (`CF-22`, `ADR-N24`, `domains/08` §3.5) backed by
 * `integration.aifina_sync_intents` + `integration.aifina_export_cursors` (`WHERE accounting_account_code LIKE '62%'`).
 *
 * Guarantees zero duplicate postings when operating concurrently alongside `AiFinaOutboxDispatcher`.
 */
abstract readonly class AiFinaExportPort
{
    /**
     * Pulls a batch of Account 62 (`62%`) sync intents with `cursor_seq > $afterCursorSeq`,
     * exposing stable `operation_id` and `idempotency_key` shared with push outbox dispatch.
     */
    #[\NoDiscard]
    abstract public function pullAccount62Batch(
        string $accountId,
        string $companyId,
        ?int $afterCursorSeq = null,
        int $limit = 100,
    ): AiFinaExportBatch;

    /**
     * Idempotently advances the Account 62 cursor only when `$batchReceiptSha256` matches the
     * RFC 8785 JCS SHA-256 digest of the pulled items up to `$upToCursorSeq`, transitioning
     * unconfirmed rows into `delivered_awaiting_posting` without overwriting `posted_confirmed`.
     */
    #[\NoDiscard]
    abstract public function ackAccount62Cursor(
        string $accountId,
        string $companyId,
        int $upToCursorSeq,
        string $ackOperationId,
        string $batchReceiptSha256,
    ): AiFinaCursorAckResult;
}
