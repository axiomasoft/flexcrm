<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use Illuminate\Database\ConnectionInterface;

/**
 * N-1 preserved Account 62 pull/ack facade (`CF-22`, `ADR-N24`) invoking pinned `SECURITY DEFINER`
 * `integration.aifina_*_v1` routines over the shared sync intent and export cursor tables.
 *
 * Ensures concurrent push + N-1 pull of the same primary document share a single `operation_id`
 * and `idempotency_key`, yielding strictly 1 general ledger posting and 0 kopeks drift.
 */
final readonly class LegacyAiFinaExportFacade extends AiFinaExportPort
{
    public const string STREAM_ACCOUNT_62 = 'account_62_receivables';

    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ConnectionInterface $db,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function pullAccount62Batch(
        string $accountId,
        string $companyId,
        ?int $afterCursorSeq = null,
        int $limit = 100,
    ): AiFinaExportBatch {
        $boundedLimit = max(1, min(500, $limit));
        $effectiveAfter = $afterCursorSeq ?? $this->readCurrentAckedSeq($accountId, $companyId, self::STREAM_ACCOUNT_62);

        $rows = $this->db->select(
            'SELECT * FROM integration.aifina_pull_account62_batch_v1(?::uuid, ?::uuid, ?, ?)',
            [$accountId, $companyId, $effectiveAfter, $boundedLimit],
        );

        $items = [];
        $nextSeq = $effectiveAfter;

        foreach ($rows as $row) {
            $arr = (array) $row;
            if (($arr['source_event_type'] ?? null) === AiFinaOutboxDispatcher::RETIRED_BILLING_EVENT) {
                // Skipping the row would acknowledge a different cursor window than the one the caller saw.
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'aifina.billing_export_retired',
                    detail: 'The CRM document window contains a retired billing intent. Reconcile it before continuing.',
                    httpStatusOverride: 409,
                );
            }
            $seq = (int) ($arr['cursor_seq'] ?? 0);
            if ($seq > $nextSeq) {
                $nextSeq = $seq;
            }
            $payloadRaw = $arr['payload_jcs'] ?? '{}';
            /** @var mixed $decodedPayload */
            $decodedPayload = is_string($payloadRaw)
                ? json_decode($payloadRaw, true, 64, JSON_THROW_ON_ERROR)
                : (is_array($payloadRaw) ? $payloadRaw : []);

            $items[] = [
                'id' => (string) ($arr['id'] ?? ''),
                'cursor_seq' => $seq,
                'operation_id' => (string) ($arr['operation_id'] ?? ''),
                'idempotency_key' => (string) ($arr['idempotency_key'] ?? ''),
                'source_event_type' => (string) ($arr['source_event_type'] ?? ''),
                'source_entity_ref' => (string) ($arr['source_entity_ref'] ?? ''),
                'document_revision' => (int) ($arr['document_revision'] ?? 1),
                'accounting_account_code' => (string) ($arr['accounting_account_code'] ?? ''),
                'total_net_minor' => (int) ($arr['total_net_minor'] ?? 0),
                'total_vat_minor' => (int) ($arr['total_vat_minor'] ?? 0),
                'total_gross_minor' => (int) ($arr['total_gross_minor'] ?? 0),
                'payload_jcs_sha256' => (string) ($arr['payload_jcs_sha256'] ?? ''),
                'delivery_state' => (string) ($arr['delivery_state'] ?? 'pending'),
                'aifina_journal_entry_id' => isset($arr['aifina_journal_entry_id']) && is_string($arr['aifina_journal_entry_id'])
                    ? $arr['aifina_journal_entry_id']
                    : null,
                'payload' => is_array($decodedPayload) ? $decodedPayload : [],
            ];
        }

        $receipt = AiFinaExportBatch::computeReceiptSha256($items, $this->canonicalizer);

        return new AiFinaExportBatch(
            accountId: $accountId,
            companyId: $companyId,
            streamCode: self::STREAM_ACCOUNT_62,
            items: $items,
            nextCursorSeq: $nextSeq,
            batchReceiptSha256: $receipt,
        );
    }

    #[\NoDiscard]
    public function ackAccount62Cursor(
        string $accountId,
        string $companyId,
        int $upToCursorSeq,
        string $ackOperationId,
        string $batchReceiptSha256,
    ): AiFinaCursorAckResult {
        if ($upToCursorSeq < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.invalid_cursor_seq',
                detail: 'ackAccount62Cursor upToCursorSeq must be >= 0.',
            );
        }

        if (preg_match('/\A[0-9a-f]{64}\z/', $batchReceiptSha256) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.invalid_batch_receipt',
                detail: 'batchReceiptSha256 must be a lowercase 64-hex SHA-256 digest.',
            );
        }

        return $this->db->transaction(function () use (
            $accountId,
            $companyId,
            $upToCursorSeq,
            $ackOperationId,
            $batchReceiptSha256,
        ): AiFinaCursorAckResult {
            $cursorRows = $this->db->select(
                'SELECT * FROM integration.aifina_get_export_cursor_v1(?::uuid, ?::uuid, ?, ?)',
                [$accountId, $companyId, self::STREAM_ACCOUNT_62, true],
            );

            $currentAcked = 0;
            if ($cursorRows !== []) {
                $existing = (array) $cursorRows[0];
                $currentAcked = (int) ($existing['acked_cursor_seq'] ?? 0);
                $prevReceipt = trim((string) ($existing['last_ack_receipt_sha256'] ?? ''));
                if ($currentAcked >= $upToCursorSeq) {
                    if ($prevReceipt !== '') {
                        if (! hash_equals($prevReceipt, $batchReceiptSha256)) {
                            throw new DomainProblem(
                                category: ProblemCategory::Conflict,
                                errorCode: 'aifina.cursor_receipt_mismatch',
                                detail: sprintf(
                                    'Batch receipt SHA-256 mismatch when acknowledging already-acked cursor %d (stored %s, got %s).',
                                    $upToCursorSeq,
                                    $prevReceipt,
                                    $batchReceiptSha256,
                                ),
                                context: [
                                    'acked_cursor_seq' => $currentAcked,
                                    'up_to_cursor_seq' => $upToCursorSeq,
                                ],
                                httpStatusOverride: 409,
                            );
                        }

                        return new AiFinaCursorAckResult(
                            accountId: $accountId,
                            companyId: $companyId,
                            streamCode: self::STREAM_ACCOUNT_62,
                            ackedCursorSeq: $currentAcked,
                            ackOperationId: $ackOperationId,
                            batchReceiptSha256: $batchReceiptSha256,
                            transitionedCount: 0,
                            idempotentReplay: true,
                        );
                    }

                    if ($currentAcked > 0) {
                        throw new DomainProblem(
                            category: ProblemCategory::Conflict,
                            errorCode: 'aifina.cursor_receipt_mismatch',
                            detail: sprintf(
                                'Cannot verify replay receipt for cursor %d because stored cursor (%d) has no recorded receipt.',
                                $upToCursorSeq,
                                $currentAcked,
                            ),
                            context: [
                                'acked_cursor_seq' => $currentAcked,
                                'up_to_cursor_seq' => $upToCursorSeq,
                            ],
                            httpStatusOverride: 409,
                        );
                    }
                }
            }

            $windowRows = $this->db->select(
                'SELECT * FROM integration.aifina_list_account62_cursor_window_v1(?::uuid, ?::uuid, ?, ?)',
                [$accountId, $companyId, $currentAcked, $upToCursorSeq],
            );

            $windowItems = array_values(array_map(static fn (mixed $r): array => (array) $r, $windowRows));
            $expectedReceipt = AiFinaExportBatch::computeReceiptSha256($windowItems, $this->canonicalizer);

            if (! hash_equals($expectedReceipt, $batchReceiptSha256)) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'aifina.cursor_receipt_mismatch',
                    detail: sprintf(
                        'Batch receipt SHA-256 mismatch when acknowledging cursor up to %d (expected %s, got %s).',
                        $upToCursorSeq,
                        $expectedReceipt,
                        $batchReceiptSha256,
                    ),
                    httpStatusOverride: 409,
                );
            }

            $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');
            $newAckedSeq = max($currentAcked, $upToCursorSeq);

            // Transition only non-terminal rows: NEVER overwrite `posted_confirmed` or `discrepancy_flagged`,
            // and bump `fence_token = fence_token + 1, locked_until = NULL` (`S06`) to fence out delayed in-flight workers!
            $commitRows = $this->db->select(
                <<<'SQL'
                    SELECT * FROM integration.aifina_commit_account62_cursor_ack_v1(
                        ?::uuid,
                        ?::uuid,
                        ?,
                        ?,
                        ?,
                        ?,
                        ?::uuid,
                        ?,
                        ?::timestamptz
                    )
                    SQL,
                [
                    $accountId,
                    $companyId,
                    self::STREAM_ACCOUNT_62,
                    $currentAcked,
                    $upToCursorSeq,
                    $newAckedSeq,
                    $ackOperationId,
                    $batchReceiptSha256,
                    $nowIso,
                ],
            );
            $commitFirst = $commitRows !== [] ? (array) $commitRows[0] : [];
            $transitioned = (int) ($commitFirst['transitioned_count'] ?? 0);

            return new AiFinaCursorAckResult(
                accountId: $accountId,
                companyId: $companyId,
                streamCode: self::STREAM_ACCOUNT_62,
                ackedCursorSeq: $newAckedSeq,
                ackOperationId: $ackOperationId,
                batchReceiptSha256: $batchReceiptSha256,
                transitionedCount: $transitioned,
                idempotentReplay: false,
            );
        });
    }

    /**
     * Legacy N-1 array envelope bridge (`facts` + `next_seq` shape compatible with `SaasBilling` pull callers).
     *
     * @return array{facts: list<array{seq: string, fact: array<string, mixed>}>, next_seq: string, batch_receipt_sha256: string}
     */
    #[\NoDiscard]
    public function pullLegacyEnvelope(
        string $accountId,
        string $companyId,
        ?int $afterCursorSeq = null,
        int $limit = 100,
    ): array {
        $batch = $this->pullAccount62Batch($accountId, $companyId, $afterCursorSeq, $limit);
        $facts = array_values(array_map(
            static fn (array $item): array => [
                'seq' => (string) ($item['cursor_seq'] ?? 0),
                'fact' => $item,
            ],
            $batch->items,
        ));

        return [
            'facts' => $facts,
            'next_seq' => (string) $batch->nextCursorSeq,
            'batch_receipt_sha256' => $batch->batchReceiptSha256,
        ];
    }

    private function readCurrentAckedSeq(string $accountId, string $companyId, string $streamCode): int
    {
        $rows = $this->db->select(
            'SELECT * FROM integration.aifina_get_export_cursor_v1(?::uuid, ?::uuid, ?, ?)',
            [$accountId, $companyId, $streamCode, false],
        );

        if ($rows === []) {
            return 0;
        }

        $first = (array) $rows[0];

        return (int) ($first['acked_cursor_seq'] ?? 0);
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
