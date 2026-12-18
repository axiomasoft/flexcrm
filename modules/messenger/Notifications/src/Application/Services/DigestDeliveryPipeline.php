<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Services;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\{ConnectionHygiene, SafeTenantRuntime};
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Contracts\DigestMailer;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use LogicException;
use Ramsey\Uuid\Uuid;
use Throwable;

/** Persist and fence operations before calling the external transport. */
final readonly class DigestDeliveryPipeline
{
    public function __construct(
        private DatabaseManager $database,
        private Notifications $notifications,
        private DigestMailer $mailer,
        private ConnectionHygiene $hygiene,
        private SafeTenantRuntime $runtime,
        private NotificationProcessScope $scopes,
        private EntityAclAuthority $authority,
        private NotificationDeliveryPolicy $policy,
        private StateMachineSqlGuard $guard,
    ) {}

    /** @return array{state: string, emailed: int, operationId?: string} */
    public function run(ScopeContext $scope): array
    {
        try {
            return $this->dispatch($scope);
        } catch (QueryException $failure) {
            if (($failure->errorInfo[0] ?? null) !== '55P03') {
                throw $failure;
            }

            return ['state' => 'deferred', 'emailed' => 0];
        }
    }

    private function dispatch(ScopeContext $scope): array
    {
        $reconciled = null;
        $operation = $this->claimUncertain($scope);
        if ($operation !== null) {
            $this->hygiene->assertIdle();
            try {
                $state = $this->mailer->status($scope->accountId, $operation->user_id, $operation->operation_id);
            } catch (Throwable) {
                $state = 'uncertain';
            }

            $reconciled = $this->settle($scope, $operation, $state);
            if ($reconciled['emailed'] > 0) {
                return $reconciled;
            }
        }
        $items = $this->notifications->dueDigest($scope);
        if ($items === []) {
            return $reconciled ?? ['state' => 'empty', 'emailed' => 0];
        }
        $reservation = $this->reserve($scope, $items);
        if ($reservation === null) {
            return $reconciled ?? ['state' => 'empty', 'emailed' => 0];
        }
        [$lease, $items] = $reservation;
        $first = $items[0];
        $access = $this->recipientAccess($scope, $first);
        $proof = $access === null ? null : $this->reference($scope, $access);
        if ($access === null || $proof === null) {
            return $this->release($scope, $lease);
        }
        $decisions = $this->permissions($access, $items);
        $allowed = array_values(array_filter($items, static fn (object $item): bool => ($decisions[$item->id] ?? null) === true));
        // Re-evaluate the exact batch with the owner, then validate the local proof and fence.
        if ($allowed !== []) {
            foreach ($this->permissions($access, $allowed) as $notice => $decision) {
                $decisions[$notice] = $decision;
            }
        }
        $snapshot = null;
        $latest = $this->recipientAccess($scope, $first, $snapshot);
        if ($latest === null || $snapshot === null || !$this->sameProof($access, $latest) || $this->reference($scope, $latest) !== $proof) {
            return $this->release($scope, $lease);
        }
        $frozen = $this->freeze($scope, $lease, $items, $decisions, $latest, $proof, $snapshot);
        if ($frozen['operation'] === null) {
            return ['state' => $frozen['state'], 'emailed' => 0];
        }
        $operation = $frozen['operation'];
        $transport = array_map(static fn (object $item): object => (object) [
            'id' => $item->id, 'recipient_id' => $item->recipient_id,
            'latest_source_event_id' => $item->latest_source_event_id, 'category' => $item->category,
        ], $frozen['items']);
        $this->hygiene->assertIdle();
        try {
            $state = $this->mailer->deliver($scope->accountId, $operation->user_id, $transport, $operation->operation_id);
        } catch (Throwable) {
            $state = 'uncertain';
        }

        return $this->settle($scope, $operation, $state);
    }

    /** @param non-empty-list<object> $items */
    private function reserve(ScopeContext $scope, array $items): ?array
    {
        return $this->worker($scope, function (Connection $db) use ($scope, $items): ?array {
            $first = $items[0];
            $key = 'notification_digest:'.$scope->accountId.':'.$first->company_id.':'.$first->recipient_id;
            if (!$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$key], false)) {
                return null;
            }
            $lease = Uuid::uuid7()->toString();
            $reserved = [];
            foreach ($items as $item) {
                if ($item->account_id !== $scope->accountId || $item->company_id === null || $item->company_id !== $first->company_id
                    || $item->recipient_id !== $first->recipient_id || $item->window_key !== $first->window_key || ($item->operation_id ?? null) !== null) {
                    throw new LogicException('Digest selection crossed a recipient or window boundary.');
                }
                $inserted = $db->affectingStatement(<<<'SQL'
                    INSERT INTO notifications.ntf_email_intents (account_id, company_id, user_id, notice_id, source_id, window_key, state, lease_token, lease_expires_at)
                    VALUES (?, ?, ?, ?, ?, ?, 'leased', ?, pg_catalog.clock_timestamp() + interval '30 seconds')
                    ON CONFLICT (account_id, company_id, user_id, notice_id, source_id) DO NOTHING
                    SQL, [$scope->accountId, $item->company_id, $item->recipient_id, $item->id, $item->latest_source_event_id, $item->window_key, $lease]);
                if ($inserted === 0) {
                    $inserted = $db->affectingStatement(<<<'SQL'
                        UPDATE notifications.ntf_email_intents SET state = 'leased', lease_token = ?, window_key = ?,
                            lease_expires_at = pg_catalog.clock_timestamp() + interval '30 seconds', updated_at = pg_catalog.clock_timestamp()
                        WHERE account_id = ? AND company_id = ? AND user_id = ? AND notice_id = ? AND source_id = ?
                            AND operation_id IS NULL AND state = 'deferred' AND retry_at <= pg_catalog.clock_timestamp()
                        SQL, [$lease, $item->window_key, $scope->accountId, $item->company_id, $item->recipient_id, $item->id, $item->latest_source_event_id]);
                }
                if ($inserted === 1) {
                    $reserved[] = $item;
                }
            }

            return $reserved === [] ? null : [$lease, $reserved];
        }, transition: true);
    }

    private function recipientAccess(ScopeContext $scope, object $item, ?string &$snapshot = null): ?MessengerAccess
    {
        return $this->scopes->verifiedRecipient($this->database, $this->runtime, $scope, $item->company_id, $item->recipient_id, $snapshot);
    }

    /** @return array<string, bool|null> */
    private function permissions(MessengerAccess $access, array $items): array
    {
        $this->hygiene->assertIdle();
        $targets = [];
        $noticeTargets = [];
        $result = [];
        foreach ($items as $item) {
            try {
                $target = $this->scopes->target($item->payload_json);
                if ($target !== null) {
                    $targets[$target->key()] = $target;
                    $noticeTargets[$item->id] = $target->key();
                } else {
                    $result[$item->id] = false;
                }
            } catch (Throwable) {
                $result[$item->id] = null;
            }
        }
        if ($targets === []) {
            return $result;
        }
        try {
            $decisions = $this->authority->checkBatch($access, array_values($targets));
        } catch (Throwable) {
            $decisions = [];
        }
        foreach ($noticeTargets as $id => $target) {
            $result[$id] = is_bool($decisions[$target] ?? null) ? $decisions[$target] : null;
        }

        return $result;
    }

    private function sameProof(MessengerAccess $before, MessengerAccess $after): bool
    {
        if (!$before->scope->matchesTransactionIdentity($after->scope)) {
            return false;
        }
        foreach (['role_revision', 'policy_epoch', 'access_epoch', 'org_epoch'] as $name) {
            if (($before->wireClaims[$name] ?? null) !== ($after->wireClaims[$name] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function reference(ScopeContext $scope, MessengerAccess $access): ?string
    {
        return $this->worker($scope, fn (Connection $db): ?string => $this->referenceInTransaction($db, $access));
    }

    private function referenceInTransaction(Connection $db, MessengerAccess $access): ?string
    {
        return $db->table('notifications.ntf_recipient_authorities')->useWritePdo()->where([
            'account_id' => $access->scope->accountId, 'company_id' => $access->companyId, 'user_id' => $access->actorId,
            'session_id' => $access->scope->extensionGucs['messenger.recipient_session_id'],
        ])->value('proof_ref');
    }

    /** Freeze only the final authorized membership, before any external transport. */
    private function freeze(ScopeContext $scope, string $lease, array $items, array $decisions, MessengerAccess $access, string $proof, string $snapshot): array
    {
        return $this->worker($scope, function (Connection $db) use ($scope, $lease, $items, $decisions, $access, $proof, $snapshot): array {
            $rows = $this->reservedRows($db, $scope, $lease);
            $proofKey = 'notification_recipient:'.$scope->accountId.':'.$access->companyId.':'.$access->actorId;
            if (count($rows) !== count($items)
                || !$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$proofKey], false)
                || $this->referenceInTransaction($db, $access) !== $proof
                || $this->scopes->recipientSnapshot($db, $scope, $access->companyId, $access->actorId) !== $snapshot) {
                return ['operation' => null, 'items' => [], 'state' => 'deferred'];
            }
            $allowed = array_values(array_filter($items, static fn (object $item): bool => ($decisions[$item->id] ?? null) === true));
            $current = $allowed === [] ? [] : $this->notifications->currentDigest($scope, $allowed);
            $eligible = array_fill_keys(array_map(static fn (object $item): string => $item->id, $current), true);
            $ids = [];
            $deferred = false;
            foreach ($rows as $row) {
                if (isset($eligible[$row->notice_id])) {
                    $ids[] = $row->id;
                    continue;
                }
                $state = ($decisions[$row->notice_id] ?? null) === false ? 'suppressed_empty' : 'deferred';
                $deferred = $deferred || $state === 'deferred';
                $this->releaseRow($db, $row->id, $lease, $state);
            }
            if ($ids === []) {
                return ['operation' => null, 'items' => [], 'state' => $deferred ? 'deferred' : 'suppressed_empty'];
            }
            $operationId = Uuid::uuid7()->toString();
            $updated = $db->table('notifications.ntf_email_intents')->whereIn('id', $ids)->where('lease_token', $lease)
                ->whereNull('operation_id')->where('state', 'leased')->whereRaw('lease_expires_at > pg_catalog.clock_timestamp()')
                ->update(['operation_id' => $operationId, 'updated_at' => $db->raw('pg_catalog.clock_timestamp()')]);
            if ($updated !== count($ids)) {
                throw new LogicException('Digest finalization lost its reservation fence.');
            }

            return ['operation' => (object) ['operation_id' => $operationId, 'lease_token' => $lease, 'user_id' => $access->actorId,
                'company_id' => $access->companyId, 'count' => count($ids)], 'items' => $current, 'state' => 'leased'];
        }, transition: true);
    }

    private function reservedRows(Connection $db, ScopeContext $scope, string $lease): array
    {
        return $db->table('notifications.ntf_email_intents')->useWritePdo()->where('account_id', $scope->accountId)
            ->where('lease_token', $lease)->whereNull('operation_id')->where('state', 'leased')
            ->whereRaw('lease_expires_at > pg_catalog.clock_timestamp()')->orderBy('id')->lock('for update nowait')->get()->all();
    }

    private function releaseRow(Connection $db, string $id, string $lease, string $state): void
    {
        $db->affectingStatement(<<<'SQL'
            UPDATE notifications.ntf_email_intents SET state = ?, lease_token = NULL, lease_expires_at = NULL,
                retry_at = pg_catalog.clock_timestamp() + interval '30 seconds', updated_at = pg_catalog.clock_timestamp()
            WHERE id = ? AND lease_token = ? AND operation_id IS NULL AND state = 'leased'
                AND lease_expires_at > pg_catalog.clock_timestamp()
            SQL, [$state, $id, $lease]);
    }

    private function release(ScopeContext $scope, string $lease): array
    {
        $this->worker($scope, function (Connection $db) use ($scope, $lease): void {
            foreach ($this->reservedRows($db, $scope, $lease) as $row) {
                $this->releaseRow($db, $row->id, $lease, 'deferred');
            }
        }, transition: true);

        return ['state' => 'deferred', 'emailed' => 0];
    }

    private function claimUncertain(ScopeContext $scope): ?object
    {
        return $this->worker($scope, static function (Connection $db) use ($scope): ?object {
            // Expired reservations have never been submitted. Frozen operations may have delivered.
            $expired = $db->table('notifications.ntf_email_intents')->useWritePdo()->where('account_id', $scope->accountId)
                ->where('state', 'leased')->whereRaw('lease_expires_at <= pg_catalog.clock_timestamp()')
                ->orderBy('lease_expires_at')->orderBy('id')->first();
            if ($expired !== null) {
                $key = 'notification_digest_expired:'.$scope->accountId.':'.$expired->lease_token;
                if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$key], false)) {
                    $expiredGroup = $db->table('notifications.ntf_email_intents')->useWritePdo()->where('account_id', $scope->accountId)
                        ->where('lease_token', $expired->lease_token)->where('state', 'leased');
                    $rows = (clone $expiredGroup)->orderBy('id')->lock('for update nowait')->get();
                    if ($rows->isNotEmpty() && (clone $expiredGroup)->whereRaw('lease_expires_at <= pg_catalog.clock_timestamp()')->count() === $rows->count()) {
                        $expiredGroup->update(['state' => $expired->operation_id === null ? 'deferred' : 'uncertain',
                            'lease_token' => null, 'lease_expires_at' => null,
                            'retry_at' => $db->raw("pg_catalog.clock_timestamp() + interval '30 seconds'"), 'updated_at' => $db->raw('pg_catalog.clock_timestamp()')]);
                    }
                }
            }
            $pending = $db->table('notifications.ntf_email_intents')->useWritePdo()->where('account_id', $scope->accountId)
                ->where('state', 'uncertain')->whereRaw('retry_at <= pg_catalog.clock_timestamp()')->orderBy('retry_at')->orderBy('id')->first();
            if ($pending === null || $pending->operation_id === null) {
                return null;
            }
            $key = 'notification_digest_reconcile:'.$scope->accountId.':'.$pending->operation_id;
            if (!$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$key], false)) {
                return null;
            }
            $group = $db->table('notifications.ntf_email_intents')->useWritePdo()->where('account_id', $scope->accountId)
                ->where('operation_id', $pending->operation_id);
            $rows = (clone $group)->orderBy('id')->lock('for update nowait')->get()->all();
            if ($rows === [] || array_filter($rows, static fn (object $row): bool => $row->state !== 'uncertain'
                || $row->company_id !== $pending->company_id || $row->user_id !== $pending->user_id)) {
                return null;
            }
            $lease = Uuid::uuid7()->toString();
            $updated = $group->where('state', 'uncertain')->whereRaw('retry_at <= pg_catalog.clock_timestamp()')->update([
                'state' => 'leased', 'lease_token' => $lease, 'lease_expires_at' => $db->raw("pg_catalog.clock_timestamp() + interval '30 seconds'"),
            ]);
            if ($updated !== count($rows)) {
                throw new LogicException('Digest reconciliation lost its group fence.');
            }

            return (object) ['operation_id' => $pending->operation_id, 'lease_token' => $lease, 'user_id' => $pending->user_id,
                'company_id' => $pending->company_id, 'count' => count($rows)];
        }, transition: true);
    }

    private function settle(ScopeContext $scope, object $operation, string $state): array
    {
        if (!in_array($state, ['transferred', 'delivered', 'uncertain'], true)) {
            $state = 'uncertain';
        }
        try {
            [$settled, $emailed] = $this->worker($scope, static function (Connection $db) use ($scope, $state, $operation): array {
                $group = $db->table('notifications.ntf_email_intents')->useWritePdo()->where([
                    'account_id' => $scope->accountId, 'operation_id' => $operation->operation_id, 'company_id' => $operation->company_id,
                    'user_id' => $operation->user_id, 'lease_token' => $operation->lease_token, 'state' => 'leased',
                ])->whereRaw('lease_expires_at > pg_catalog.clock_timestamp()');
                if ((clone $group)->orderBy('id')->lock('for update nowait')->get()->count() !== $operation->count) {
                    return [false, 0];
                }
                $settled = $group->update(['state' => $state, 'lease_token' => null, 'lease_expires_at' => null,
                    'retry_at' => $db->raw("pg_catalog.clock_timestamp() + interval '30 seconds'"), 'updated_at' => $db->raw('pg_catalog.clock_timestamp()')]);
                if ($settled !== $operation->count) {
                    throw new LogicException('Digest settlement lost its group fence.');
                }
                $emailed = in_array($state, ['transferred', 'delivered'], true)
                    ? $db->affectingStatement(<<<'SQL'
                        UPDATE notifications.notifications AS n SET emailed_at = pg_catalog.clock_timestamp()
                        FROM notifications.ntf_email_intents AS i
                        WHERE i.account_id = ? AND i.operation_id = ? AND i.company_id = ? AND i.user_id = ?
                            AND n.id = i.notice_id AND n.company_id = i.company_id AND n.recipient_id = i.user_id
                            AND n.latest_source_event_id = i.source_id AND n.emailed_at IS NULL
                        SQL, [$scope->accountId, $operation->operation_id, $operation->company_id, $operation->user_id]) : 0;

                return [true, $emailed];
            }, transition: true);
        } catch (QueryException $failure) {
            if (($failure->errorInfo[0] ?? null) !== '55P03') {
                throw $failure;
            }
            [$settled, $emailed] = [false, 0];
        }

        return ['state' => $settled ? $state : 'uncertain', 'emailed' => $emailed, 'operationId' => $operation->operation_id];
    }

    private function worker(ScopeContext $scope, callable $work, bool $transition = false): mixed
    {
        $db = $this->database->connection('pgsql');
        if (!$scope->scopeMode->isSystem() || $scope->binding === null || $db->getConfig('username') !== 'messenger_worker') {
            throw new LogicException('A bound notification worker is required.');
        }

        return $this->runtime->run($db, $scope, fn (Connection $connection): mixed => $transition
            ? $this->guard->runGuarded('notifications.email_intent', ['notifications.ntf_email_intents'],
                static fn (): mixed => $work($connection), $connection, gucName: 'flexcrm.fsm_guard_token')
            : $work($connection));
    }
}
