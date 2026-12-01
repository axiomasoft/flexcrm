<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Audit\Application\Ports\AuditOutboxCarrier;
use FlexCrm\Modules\Audit\Contracts\PublishedEventReceipt;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use RuntimeException;

final readonly class PgAuditOutboxCarrier implements AuditOutboxCarrier
{
    public function __construct(private ConnectionInterface $db, private OutboxWriter $writer) {}

    public function enqueue(ScopeContext $scope, EventEnvelope $event, array $consumers): PublishedEventReceipt
    {
        $jcs = $this->writer->canonicalizePayload($event->payload);
        if (!hash_equals($jcs['digest'], $event->payloadSha256)) {
            throw new InvalidArgumentException('Outbox event payload commitment does not match.');
        }
        foreach ($consumers as $consumer) {
            if (!is_string($consumer) || preg_match('/\A[a-z][a-z0-9._-]{0,62}\z/', $consumer) !== 1) {
                throw new InvalidArgumentException('Invalid audit outbox consumer.');
            }
        }
        $occurredAt = (int) $event->occurredAt->format('Uv');
        $consumers = array_values(array_unique($consumers));

        return TenantSqlTransaction::run($this->db, $scope, function () use ($event, $jcs, $consumers, $occurredAt): PublishedEventReceipt {
            $id = $this->db->scalar(<<<'SQL'
                SELECT integration.enqueue_outbox_v1(?::uuid, ?, ?, ?, ?, ?::bigint, ?::uuid, ?::uuid,
                    ?, ?, ?, ?::uuid, ?::uuid, ?::bigint, ?::jsonb, ?::varchar, ?::varchar, ?::uuid, ?::uuid,
                    ?::timestamptz, '{}'::jsonb, ?::integer)::text
                SQL, [
                $event->eventId, $event->producerCell, $event->routingScope, $event->eventType,
                $event->orderingKey, $event->orderingSeq, $event->accountId, $event->scopeId,
                $event->originScopeType, $event->originScopeId, $event->actorType, $event->actorId, $event->activeRoleId,
                $event->revision, $jcs['canonical'], $jcs['digest'], $event->traceparent, $event->causationId,
                $event->correlationId, $event->occurredAt->format('Y-m-d\TH:i:s.uP'), $event->schemaVersion,
            ]);
            $created = $this->db->scalar(<<<'SQL'
                INSERT INTO audit.sys_audit_outbox_pending (account_id, event_id, consumers, occurred_at_ms)
                VALUES (?, ?, ?::text[], ?) RETURNING created_at::text
                SQL, [$event->accountId, $event->eventId, '{'.implode(',', $consumers).'}', $occurredAt]);
            if ($id !== $event->eventId || !is_string($created)) {
                throw new RuntimeException('Outbox enqueue did not persist its pending relay.');
            }

            return new PublishedEventReceipt($id, $created, $occurredAt, false, $consumers);
        });
    }

    public function relay(ScopeContext $scope, int $limit = 100): ?int
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($limit): ?int {
            $rows = $this->db->select(<<<'SQL'
                SELECT event_id, consumers::text, occurred_at_ms FROM audit.sys_audit_outbox_pending
                WHERE tx_id < pg_snapshot_xmin(pg_current_snapshot())
                ORDER BY tx_id, event_id LIMIT ? FOR UPDATE SKIP LOCKED
                SQL, [max(1, min($limit, 500))], false);
            $oldest = null;
            foreach ($rows as $row) {
                $created = $this->db->scalar('SELECT integration.appendevt(?::uuid, ?::text[])', [$row->event_id, $row->consumers]);
                if ($created === null || $this->db->delete('DELETE FROM audit.sys_audit_outbox_pending WHERE event_id = ?', [$row->event_id]) !== 1) {
                    throw new RuntimeException('A fenced audit carrier event could not be relayed.');
                }
                $oldest = min($oldest ?? PHP_INT_MAX, (int) $row->occurred_at_ms);
            }

            return $oldest;
        });
    }
}
