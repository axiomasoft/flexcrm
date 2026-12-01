<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Audit\Application\Webhooks\DeliveryResult;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookDeliveryStore;
use Illuminate\Database\ConnectionInterface;
use Ramsey\Uuid\Uuid;

final readonly class PgWebhookDeliveryStore implements WebhookDeliveryStore
{
    public function __construct(private ConnectionInterface $db, private OutboxWriter $outbox) {}

    public function claim(ScopeContext $scope, string $id, string $token): ?array
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($id, $token): ?array {
            $row = $this->db->selectOne(<<<'SQL'
                SELECT d.*, extract(epoch FROM d.attempt_window_start)::bigint AS started,
                    encode(s.signing_secret_encrypted, 'hex') AS active_secret,
                    encode(s.previous_secret_encrypted, 'hex') AS previous_secret,
                    extract(epoch FROM s.previous_secret_expires_at)::bigint AS previous_expires
                FROM comms.webhook_deliveries d
                JOIN comms.webhook_subscriptions s ON s.id = d.subscription_id AND s.company_id = d.company_id
                WHERE d.id = ? AND d.status IN ('pending', 'retrying') AND d.next_retry_at <= statement_timestamp()
                    AND d.attempt_count < 10 AND s.is_active AND s.deleted_at IS NULL
                    AND d.destination_url = s.target_url
                    AND d.projection_role_id IS NOT DISTINCT FROM s.active_role_id
                    AND (s.circuit_open_until IS NULL OR s.circuit_open_until <= statement_timestamp())
                FOR UPDATE OF d, s SKIP LOCKED
                SQL, [$id], false);
            if ($row === null) {
                return null;
            }
            $this->db->table('comms.webhook_deliveries')->where('id', $id)->increment('revision', 1, [
                'status' => 'delivering', 'attempt_token' => $token, 'attempt_count' => ++$row->attempt_count,
                'lease_until' => $this->db->raw("statement_timestamp() + interval '30 seconds'"),
            ]);

            return (array) $row;
        });
    }

    public function settle(ScopeContext $scope, string $id, string $token, DeliveryResult $result,
        string $status, ?int $delaySeconds): void
    {
        TenantSqlTransaction::run($this->db, $scope, function () use ($scope, $id, $token, $result, $status, $delaySeconds): void {
            $query = $this->db->table('comms.webhook_deliveries')->where('id', $id)
                ->where('status', 'delivering')->where('attempt_token', $token)
                ->whereRaw('lease_until > statement_timestamp()');
            $row = (clone $query)->lock('FOR UPDATE NOWAIT')->first();
            if ($row === null) {
                return;
            }
            $values = ['last_http_status' => $result->status, 'last_error_code' => $result->error];
            if ($status === 'delivering') {
                $query->update($values);

                return;
            }
            $query->increment('revision', 1, $values + ['status' => $status, 'attempt_token' => null, 'lease_until' => null,
                'next_retry_at' => $delaySeconds === null ? null : gmdate('Y-m-d H:i:s+00', time() + $delaySeconds),
                'dead_lettered_at' => $status === 'dead_lettered' ? $this->db->raw('statement_timestamp()') : null]);

            if ($status === 'dead_lettered') {
                $this->deadLetter($scope, $row);
            } elseif ($status === 'succeeded') {
                $this->db->table('comms.webhook_subscriptions')->where('id', $row->subscription_id)
                    ->where('is_active', true)->where('target_url', $row->destination_url)
                    ->whereRaw('active_role_id IS NOT DISTINCT FROM ?::uuid', [$row->projection_role_id])
                    ->where('consecutive_failures', '>', 0)->increment('revision', 1, ['consecutive_failures' => 0]);
                $this->event($scope, $row, 'webhook.delivery.succeeded');
            } else {
                $this->event($scope, $row, 'webhook.delivery.failed');
            }
        });
    }

    private function deadLetter(ScopeContext $scope, object $row): void
    {
        $this->db->insert(<<<'SQL'
            INSERT INTO comms.webhook_dlq (account_id, company_id, delivery_id, delivery_revision, subscription_id,
                outbox_event_id, payload_jcs_sha256, attempt_count, last_http_status, last_error_code, dead_lettered_at)
            SELECT account_id, company_id, id, revision, subscription_id, outbox_event_id,
                payload_jcs_sha256, attempt_count, last_http_status, last_error_code, dead_lettered_at
            FROM comms.webhook_deliveries WHERE id = ?
            SQL, [$row->id]);
        $this->event($scope, $row, 'webhook.delivery.dead_lettered');
        $subscription = $this->db->selectOne(<<<'SQL'
            UPDATE comms.webhook_subscriptions
               SET consecutive_failures = consecutive_failures + 1, revision = revision + 1,
                   is_active = consecutive_failures < 2,
                   circuit_open_until = CASE WHEN consecutive_failures >= 2
                       THEN statement_timestamp() + interval '1 day' ELSE NULL END
             WHERE id = ? AND is_active AND target_url = ?
                 AND active_role_id IS NOT DISTINCT FROM ?::uuid
             RETURNING is_active
            SQL, [$row->subscription_id, $row->destination_url, $row->projection_role_id], false);
        if ($subscription !== null && !$subscription->is_active) {
            $this->event($scope, $row, 'webhook.subscription.paused');
        }
    }

    private function event(ScopeContext $scope, object $row, string $type): void
    {
        $eventId = Uuid::uuid7()->toString();
        $revision = $row->revision + 1;
        $event = $this->outbox->buildEnvelope($eventId, $type, 'comms', 'intra_account',
            $scope->accountId, $scope->scopeId, 'company', (string) $scope->scopeId, 'system', null, null,
            'webhook:'.$eventId, 1, $revision, $row->traceparent,
            ['delivery_id' => $row->id, 'subscription_id' => $row->subscription_id,
                'is_mandatory_immediate' => $type === 'webhook.subscription.paused']);
        $receipt = $this->outbox->write($this->db, $event);
        if ($receipt->eventId !== $eventId) {
            throw new \RuntimeException('Webhook event identity changed during publish.');
        }
    }
}
