<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Outbox;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Outbox\Contracts\EventPublisherInterface;
use FlexChassis\Outbox\Contracts\OutboxPublishReceipt;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Billing\Contracts\AiFinaExporter;
use FlexCrm\Modules\Billing\Domain\Events\SubledgerJournalReadyV1;
use Illuminate\Database\ConnectionInterface;

/**
 * Transactional Outbox publisher for `billing.subledger.journal_ready.v1` -> `iFina` (`ADR-N22`, `ADR-N24`, `CF-22`, `S04`, `S05`, `S06`).
 *
 * Enforces:
 * - `S04`: Strictly inside caller's `Tx1` (`transactionLevel() > 0`) with zero external network/Redis I/O inside `Tx1`.
 * - `S05`: Durable outbox row keyed idempotently by `(account_id, operation_id)` with RFC 8785 JCS SHA-256 digest.
 * - `S06`: Worker-lease fenced consumption columns (`fenced_worker_id`, `fenced_until`) for uncertain-outcome retention.
 * - Separates `ratable_over_period` vs `upon_consumption` revenue lines in the canonical payload.
 */
final readonly class SubledgerToAiFinaOutboxPublisher
{
    public const string CONSUMER_ID = AiFinaExporter::PRIMARY_CONSUMER;

    private JcsCanonicalizer $jcs;
    private OutboxWriter $outboxWriter;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     */
    public function __construct(
        private ConnectionInterface|Closure $connection,
        private ?EventPublisherInterface $chassisPublisher = null,
        ?JcsCanonicalizer $jcs = null,
        ?OutboxWriter $outboxWriter = null,
    ) {
        $this->jcs = $jcs ?? new JcsCanonicalizer();
        $this->outboxWriter = $outboxWriter ?? new OutboxWriter(schema: 'integration', rejectFloats: true);
    }

    /**
     * Persists `SubledgerJournalReadyV1` inside the active DB transaction (`Tx1`).
     *
     * @return array{
     *     event_id: string,
     *     event_type: string,
     *     operation_id: string,
     *     payload_sha256: string,
     *     chassis_receipt: ?OutboxPublishReceipt
     * }
     */
    public function publish(SubledgerJournalReadyV1 $event, int $orderingSeq = 1): array
    {
        $db = $this->db();
        if ($db->transactionLevel() <= 0) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'billing.outbox_transaction_required',
                detail: 'SubledgerJournalReadyV1 must be persisted inside an active database transaction (Tx1).',
                httpStatusOverride: 409,
            );
        }

        $payload = $event->toPayload();
        $canonicalJson = $this->jcs->canonicalizeValue($payload, zeroFloat: true);
        $payloadSha256 = hash('sha256', $canonicalJson);

        $db->statement(
            <<<'SQL'
            INSERT INTO billing.billium_subledger_outbox (
                id,
                account_id,
                seller_ref,
                environment,
                invoice_id,
                operation_id,
                event_type,
                payload_jcs,
                payload_sha256,
                ratable_lines_count,
                upon_consumption_lines_count,
                total_net_minor,
                total_vat_minor,
                total_gross_minor,
                delivery_state,
                occurred_at
            ) VALUES (
                CAST(? AS uuid),
                CAST(? AS uuid),
                ?,
                ?,
                CAST(? AS uuid),
                ?,
                ?,
                CAST(? AS jsonb),
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                'pending',
                CAST(? AS timestamptz)
            )
            ON CONFLICT (account_id, operation_id) DO NOTHING
            SQL,
            [
                $event->eventId,
                $event->accountId,
                $event->sellerRef,
                $event->environment,
                $event->invoiceId,
                $event->operationId,
                SubledgerJournalReadyV1::EVENT_NAME,
                $canonicalJson,
                $payloadSha256,
                count($event->ratableOverPeriodLines),
                count($event->uponConsumptionLines),
                $event->totalNetMinor,
                $event->totalVatMinor,
                $event->totalGrossMinor,
                $event->occurredAt->format('Y-m-d\TH:i:s.u\Z'),
            ],
        );

        $row = $db->selectOne(
            <<<'SQL'
            SELECT id, payload_sha256
              FROM billing.billium_subledger_outbox
             WHERE account_id = CAST(? AS uuid)
               AND operation_id = ?
            SQL,
            [$event->accountId, $event->operationId],
            false,
        );
        $stored = self::storedJournal($row);
        if ($stored === null || !hash_equals($payloadSha256, $stored['payload_sha256'])) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'billing.subledger_journal_unproven',
                detail: 'Subledger journal proof is missing or does not match this settlement.',
                context: [
                    'account_id' => $event->accountId,
                    'operation_id' => $event->operationId,
                ],
                httpStatusOverride: 409,
            );
        }

        $chassisReceipt = null;
        if ($this->chassisPublisher !== null) {
            $envelope = $this->outboxWriter->buildEnvelope(
                eventId: $event->eventId,
                eventType: SubledgerJournalReadyV1::EVENT_NAME,
                producerCell: 'central',
                routingScope: 'account',
                accountId: $event->accountId,
                scopeId: null,
                originScopeType: 'account',
                originScopeId: $event->accountId,
                actorType: 'system',
                actorId: null,
                activeRoleId: null,
                orderingKey: 'billing:subledger:'.$event->accountId,
                orderingSeq: $orderingSeq,
                revision: 1,
                traceparent: null,
                payload: $payload,
                schemaVersion: SubledgerJournalReadyV1::SCHEMA_VERSION,
                occurredAt: $event->occurredAt,
            );
            $chassisReceipt = $this->chassisPublisher->publish($db, $envelope, [self::CONSUMER_ID]);
        }

        return [
            'event_id' => $stored['id'],
            'event_type' => SubledgerJournalReadyV1::EVENT_NAME,
            'operation_id' => $event->operationId,
            'payload_sha256' => $stored['payload_sha256'],
            'chassis_receipt' => $chassisReceipt,
        ];
    }

    /**
     * @return array{id: string, payload_sha256: string}|null
     */
    private static function storedJournal(mixed $row): ?array
    {
        $data = match (true) {
            $row instanceof \stdClass => get_object_vars($row),
            is_array($row) => $row,
            default => null,
        };
        if (!is_array($data)) {
            return null;
        }
        $id = $data['id'] ?? null;
        $hash = $data['payload_sha256'] ?? null;
        if (!is_string($id) || $id === '' || !is_string($hash) || $hash === '') {
            return null;
        }

        return ['id' => $id, 'payload_sha256' => $hash];
    }

    private function db(): ConnectionInterface
    {
        return $this->connection instanceof Closure ? ($this->connection)() : $this->connection;
    }
}
