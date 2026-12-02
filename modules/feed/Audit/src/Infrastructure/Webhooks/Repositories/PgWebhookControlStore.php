<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookControlStore;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\Query\Builder;
use Ramsey\Uuid\Uuid;

final readonly class PgWebhookControlStore implements WebhookControlStore
{
    private const array SUBSCRIPTION_FIELDS = ['id', 'target_url', 'active_role_id', 'is_active', 'revision',
        'consecutive_failures', 'circuit_open_until', 'previous_secret_expires_at', 'deleted_at'];
    private const array DELIVERY_FIELDS = ['id', 'subscription_id', 'outbox_event_id', 'event_type', 'payload_jcs_sha256',
        'attempt_count', 'status', 'next_retry_at', 'last_http_status', 'last_error_code', 'dead_lettered_at', 'revision'];

    public function __construct(private ConnectionInterface $db, private OutboxWriter $outbox) {}

    public function page(ScopeContext $scope, bool $deliveries, ?string $after, int $limit): array
    {
        return $this->transaction($scope, true, function () use ($deliveries, $after, $limit): array {
            $query = $this->publicQuery($deliveries);
            if (!$deliveries) {
                $query->whereNull('deleted_at');
            }
            if ($after !== null) {
                $query->where('id', '>', $after);
            }
            $rows = $query->orderBy('id')->limit($limit + 1)->get()->all();
            $more = count($rows) > $limit;
            if ($more) {
                array_pop($rows);
            }

            return [
                'items' => array_map($this->project(...), $rows),
                'next_cursor' => $more ? end($rows)->id : null,
            ];
        });
    }

    public function delivery(ScopeContext $scope, string $id): array
    {
        return $this->transaction($scope, true, fn (): array => $this->read(true, $id));
    }

    public function create(ScopeContext $scope, string $id, string $key, string $digest, array $values): array
    {
        return $this->transaction($scope, false, function () use ($scope, $id, $key, $digest, $values): array {
            $events = $this->eventArray($values['event_types']);
            $inserted = $this->db->affectingStatement(
                'INSERT INTO comms.webhook_subscriptions
                (id, account_id, company_id, create_key, target_url, event_types, active_role_id,
                    signing_secret_encrypted, command_receipts, operator_id)
                VALUES (?, ?, ?, ?, ?, ?::text[], ?, decode(?, \'hex\'), ?::jsonb, ?)
                ON CONFLICT (company_id, create_key) DO NOTHING',
                [$id, $scope->accountId, $scope->scopeId, $key, $values['target_url'], $events,
                    $values['active_role_id'] ?? null, $values['signing_secret_encrypted'], $this->encode(['create' => $digest]), $scope->actorId],
            );
            $saved = $this->db->table('comms.webhook_subscriptions')->where('create_key', $key)->sole(['id', 'command_receipts']);
            $ledger = json_decode($saved->command_receipts, true, flags: JSON_THROW_ON_ERROR);
            if (($ledger['create']['digest'] ?? $ledger['create'] ?? null) !== $digest) {
                throw new DomainProblem(ProblemCategory::Conflict, 'audit.idempotency_key_conflict', 'Idempotency key conflict.');
            }

            if ($inserted === 0) {
                return $ledger['create']['result'] ?? $this->read(false, $saved->id);
            }
            $result = $this->read(false, $saved->id);
            $this->db->table('comms.webhook_subscriptions')->where('id', $saved->id)->update([
                'command_receipts' => $this->encode(['create' => ['digest' => $digest, 'result' => $result]]),
            ]);
            $this->event($scope, 'webhook.subscription.created', $saved->id, $result);

            return $result;
        });
    }

    public function mutate(ScopeContext $scope, string $command, string $id, string $key, string $digest,
        string $revision, array $values): array
    {
        return $this->transaction($scope, false, function () use ($scope, $command, $id, $key, $digest, $revision, $values): array {
            $delivery = $command === 'replay';
            $query = $this->table($delivery)->where('id', $id);
            $row = (clone $query)->lock('FOR UPDATE NOWAIT')->first();
            if ($row === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'audit.webhook_not_found', 'Webhook subscription not found.');
            }
            $ledger = json_decode($row->command_receipts, true, flags: JSON_THROW_ON_ERROR);
            $keyHash = hash('sha256', $key);
            if (isset($ledger[$keyHash])) {
                if ($ledger[$keyHash]['digest'] !== $digest) {
                    throw new DomainProblem(ProblemCategory::Conflict, 'audit.idempotency_key_conflict', 'Idempotency key conflict.');
                }

                return $ledger[$keyHash]['result'];
            }
            if ((string) $row->revision !== $revision) {
                throw new DomainProblem(ProblemCategory::PreconditionFailed, 'audit.webhook_revision_conflict', 'Webhook revision conflict.');
            }
            if (count($ledger) >= 1024) {
                throw new DomainProblem(ProblemCategory::Conflict, 'audit.webhook_command_limit', 'Webhook command ledger limit reached.');
            }
            if (!$delivery && $row->deleted_at !== null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'audit.webhook_not_found', 'Webhook subscription not found.');
            }
            if (in_array($command, ['update', 'delete'], true) && $this->table(true)
                ->where('subscription_id', $id)->where('status', 'delivering')->exists()) {
                throw new DomainProblem(ProblemCategory::Conflict, 'audit.webhook_delivery_in_progress', 'Webhook delivery is in progress.');
            }
            $result = $this->apply($scope, $row, $command, $values, $query);
            if ($command !== 'test') {
                $event = match ($command) {
                    'replay' => 'webhook.delivery.replayed',
                    'rotate' => 'webhook.subscription.secret_rotated',
                    'delete' => 'webhook.subscription.deleted',
                    default => 'webhook.subscription.updated',
                };
                $this->event($scope, $event, $delivery ? $row->subscription_id : $id, $result, $delivery);
            }
            $ledger[$keyHash] = ['digest' => $digest, 'result' => $result];
            $query->update(['command_receipts' => $this->encode($ledger)]);

            return $result;
        });
    }

    private function apply(ScopeContext $scope, object $row, string $command, array $values, Builder $query): array
    {
        if ($command === 'test') {
            if (!$row->is_active) {
                throw new DomainProblem(ProblemCategory::Conflict, 'audit.webhook_subscription_paused', 'Webhook subscription is paused.');
            }
            $id = Uuid::uuid7()->toString();
            $body = '{"test":true}';
            $this->table(true)->insert([
                'id' => $id, 'account_id' => $scope->accountId, 'company_id' => $scope->scopeId,
                'subscription_id' => $row->id, 'outbox_event_id' => $id, 'event_type' => 'webhook.subscription.test',
                'traceparent' => '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-00',
                'destination_url' => $row->target_url, 'projection_role_id' => $row->active_role_id,
                'raw_body' => $body, 'payload_jcs_sha256' => hash('sha256', $body),
            ]);
            $query->increment('revision');

            return $this->read(true, $id);
        }

        $now = $this->db->raw('statement_timestamp()');
        if ($command === 'rotate') {
            if ($row->previous_secret_expires_at !== null
                && new \DateTimeImmutable($row->previous_secret_expires_at) > new \DateTimeImmutable()) {
                throw new DomainProblem(ProblemCategory::Conflict, 'audit.webhook_rotation_in_progress', 'Webhook secret rotation is already in progress.');
            }
            $query->update([
                'previous_secret_encrypted' => $this->db->raw('signing_secret_encrypted'),
                'previous_secret_expires_at' => $this->db->raw("statement_timestamp() + interval '24 hours'"),
            ]);
            $this->db->update("UPDATE comms.webhook_subscriptions SET signing_secret_encrypted = decode(?, 'hex') WHERE id = ?",
                [$values['signing_secret_encrypted'], $row->id]);
            $values = [];
        }
        if ($command === 'delete') {
            $values = ['is_active' => false, 'deleted_at' => $now];
        }
        if ($command === 'replay') {
            if ($row->status !== 'dead_lettered' || $row->last_error_code === 'proxyma_delivery_unresolved'
                || !$this->table(false)->where('id', $row->subscription_id)->where('is_active', true)->exists()) {
                throw new DomainProblem(ProblemCategory::Conflict, 'audit.webhook_replay_unavailable', 'Webhook delivery replay is unavailable.');
            }
            $values = ['status' => 'pending', 'attempt_count' => 0, 'next_retry_at' => $now, 'attempt_window_start' => $now,
                'dead_lettered_at' => null, 'last_http_status' => null, 'last_error_code' => null];
        }
        if (array_key_exists('event_types', $values)) {
            $this->db->update('UPDATE comms.webhook_subscriptions SET event_types = ?::text[] WHERE id = ?',
                [$this->eventArray($values['event_types']), $row->id]);
            unset($values['event_types']);
        }
        if (($values['is_active'] ?? null) === true) {
            $values += ['consecutive_failures' => 0, 'circuit_open_until' => null];
        }
        if ($command === 'update') {
            $values += ['operator_id' => $scope->actorId];
        }
        $query->increment('revision', 1, $values);

        return $this->read($command === 'replay', $row->id);
    }

    private function event(ScopeContext $scope, string $type, string $subscription, array $result, bool $delivery = false): void
    {
        $eventId = Uuid::uuid7()->toString();
        $trace = '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-00';
        $payload = ['subscription_id' => $subscription];
        if ($delivery) {
            $payload['delivery_id'] = $result['id'];
        }
        $event = $this->outbox->buildEnvelope($eventId, $type, 'comms', 'intra_account',
            $scope->accountId, $scope->scopeId, 'company', (string) $scope->scopeId, 'human', $scope->actorId, $scope->activeRoleId,
            'webhook:'.$eventId, 1, (int) $result['revision'], $trace, $payload);
        $receipt = $this->outbox->write($this->db, $event);
        if ($receipt->eventId !== $eventId) {
            throw new \RuntimeException('Webhook event identity changed during publish.');
        }
    }

    private function transaction(ScopeContext $scope, bool $readOnly, callable $work): array
    {
        try {
            return TenantSqlTransaction::run($this->db, $scope, $work, readOnly: $readOnly);
        } catch (QueryException $e) {
            throw ($e->errorInfo[0] ?? null) === '55P03'
                ? new DomainProblem(ProblemCategory::Conflict, 'audit.webhook_command_in_progress', 'Webhook command is in progress.')
                : new DomainProblem(ProblemCategory::Unavailable, 'audit.webhook_storage_unavailable', 'Webhook storage is unavailable.');
        }
    }

    private function read(bool $deliveries, string $id): array
    {
        $row = $this->publicQuery($deliveries)->where('id', $id)->first();

        return $row === null ? throw new DomainProblem(ProblemCategory::NotFound, 'audit.webhook_not_found', 'Webhook record not found.') : $this->project($row);
    }

    private function publicQuery(bool $deliveries): Builder
    {
        $query = $this->table($deliveries)->select($deliveries ? self::DELIVERY_FIELDS : self::SUBSCRIPTION_FIELDS);

        return $deliveries ? $query : $query->selectRaw('to_json(event_types)::text AS event_types');
    }

    private function table(bool $deliveries): Builder
    {
        return $this->db->table($deliveries ? 'comms.webhook_deliveries' : 'comms.webhook_subscriptions');
    }

    private function project(object $row): array
    {
        $result = (array) $row;
        if (isset($result['event_types'])) {
            $result['event_types'] = json_decode($result['event_types'], true, flags: JSON_THROW_ON_ERROR);
        }

        return $result;
    }

    private function eventArray(array $events): string
    {
        // The application admits only fixed event type literals.
        return '{'.implode(',', $events).'}';
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}
