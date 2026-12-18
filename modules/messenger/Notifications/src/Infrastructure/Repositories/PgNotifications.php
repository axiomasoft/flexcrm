<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy;
use FlexCrm\Modules\Notifications\Application\Actions\UpdateNotificationPreferenceAction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgMessengerTransaction;
use FlexCrm\Modules\Notifications\Application\Dtos\ReadActionInboxInput;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use FlexCrm\Modules\Notifications\Infrastructure\IsolatedNotificationTestTransport;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use FlexCrm\Messenger\MessengerAdmissionProof;
use Ramsey\Uuid\Uuid;
use LogicException;
use stdClass;

final readonly class PgNotifications implements Notifications
{
    public function __construct(
        private DatabaseManager $database,
        private SafeTenantRuntime $runtime,
        private PgMessengerTransaction $transaction,
        private ReadActionInboxRepository $inbox,
        private NotificationDeliveryPolicy $policy,
        private Application $app,
    ) {}

    public function stage(?string $company, NotificationInput $input, bool $publishRealtime = true): bool
    {
        $db = $this->database->connection('pgsql');
        if ($db->transactionLevel() !== 1) {
            throw new LogicException('Notification staging requires a bound transaction.');
        }

        return $this->stageBatch($company, [$input], $publishRealtime) === 1;
    }

    public function stageBatch(?string $company, array $items, bool $publishRealtime = true): int
    {
        $db = $this->database->connection('pgsql');
        if ($db->transactionLevel() !== 1) {
            throw new LogicException('Notification staging requires a bound transaction.');
        }
        if ($items === [] || count($items) > 500) {
            throw new LogicException('A notification batch must contain 1 to 500 items.');
        }

        $payload = [];
        foreach ($items as $item) {
            if (!$item instanceof NotificationInput) {
                throw new LogicException('Notification batch items must be normalized inputs.');
            }
            $body = json_decode($item->payloadJson, false, 512, JSON_THROW_ON_ERROR);
            $payload[] = [
                'source' => $item->source,
                'recipient' => $item->recipient,
                'category' => $item->category,
                'urgency' => $item->urgency,
                'key' => $item->coalescingKey === null ? null : 'scope:v1:'.hash('sha256', json_encode([
                    $company, $item->category, $body->source ?? null, $body->task_id ?? null, $item->coalescingKey,
                ], JSON_THROW_ON_ERROR)),
                'payload' => $body,
            ];
        }

        return (int) $db->scalar(
            'SELECT notifications.dispatch_notification_batch_v1(?, ?::jsonb, ?)',
            [$company, json_encode($payload, JSON_THROW_ON_ERROR), $publishRealtime],
            false,
        );
    }

    public function inbox(ScopeContext $scope, ?string $before, bool $unreadOnly): array
    {
        return $this->run($scope, static function (Connection $db) use ($scope, $before, $unreadOnly): array {
            $query = $db->table('notifications.ntf_notifications')->useWritePdo()->where([
                'account_id' => $scope->accountId,
                'company_id' => $scope->scopeId,
                'recipient_id' => $scope->actorId,
            ]);
            if ($unreadOnly) {
                $query->whereNull('read_at');
            }
            if ($before !== null) {
                $query->where('id', '<', $before);
            }
            $rows = $query->orderByDesc('id')->limit(51)->get([
                'id', 'category', 'urgency', 'is_mandatory_immediate', 'item_count', 'payload_json', 'read_at', 'created_at',
            ])->all();
            $more = count($rows) === 51;
            if ($more) {
                array_pop($rows);
            }
            foreach ($rows as $row) {
                $row->payload_json = json_decode($row->payload_json, flags: JSON_THROW_ON_ERROR);
            }

            return ['items' => $rows, 'next_cursor' => $more ? end($rows)->id : null];
        });
    }

    public function inboxPage(ScopeContext $scope, ReadActionInboxInput $input): array
    {
        return $this->run($scope, function (Connection $db) use ($scope, $input): array {
            $this->recordRecipient($db, $scope);

            return $this->inbox->page($db, $scope, $input);
        });
    }

    public function inboxEntry(ScopeContext $scope, string $id): ?stdClass
    {
        return $this->run($scope, function (Connection $db) use ($scope, $id): ?stdClass {
            $this->recordRecipient($db, $scope);

            return $this->inbox->entry($db, $scope, $id);
        });
    }

    private function recordRecipient(Connection $db, ScopeContext $scope): void
    {
        if (!$this->app->bound(MessengerAdmissionProof::class)) {
            return;
        }
        $reference = $this->app->make(MessengerAdmissionProof::class)->recipientReference($db, $scope);
        if ($reference === null) {
            return;
        }
        $key = 'notification_recipient:'.$scope->accountId.':'.$scope->scopeId.':'.$scope->actorId;
        if (!$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$key], false)) {
            return;
        }
        $db->table('notifications.ntf_recipient_authorities')->upsert([
            'account_id' => $scope->accountId, 'user_id' => $scope->actorId, 'company_id' => $scope->scopeId,
            'session_id' => $reference['session_id'], 'proof_ref' => json_encode($reference, JSON_THROW_ON_ERROR),
            'observed_at' => $db->raw('pg_catalog.clock_timestamp()'),
        ], ['account_id', 'company_id', 'user_id', 'session_id'], ['proof_ref', 'observed_at']);
    }

    public function markInboxRead(ScopeContext $scope, ?string $id): ?int
    {
        return $this->run($scope, fn (Connection $db): ?int => $this->inbox->markRead($db, $scope, $id));
    }

    public function markRead(ScopeContext $scope, ?string $id): int
    {
        return $this->markInboxRead($scope, $id) ?? 0;
    }

    public function preferences(ScopeContext $scope): array
    {
        return $this->run($scope, fn (Connection $db): array => $this->readMatrix($db, $scope));
    }

    private function readMatrix(Connection $db, ScopeContext $scope): array
    {
        $rows = $db->table('notifications.preferences')->useWritePdo()->where('account_id', $scope->accountId)
            ->where('user_id', $scope->actorId)->whereRaw("left(category, 4) <> 'sub_'")->orderBy('category')
            ->get(['category', 'digest_mode', 'quiet_hours_json', 'channel_modes'])->all();

        return self::publicMatrix($rows);
    }

    public function entitySubscription(ScopeContext $scope, string $kind, string $id): ?object
    {
        if ($scope->activeRoleId === null) {
            throw new LogicException('A current role is required to read a subscription.');
        }
        $key = 'sub_'.substr(hash('sha256', $kind.':'.$id), 0, 32);
        return $this->run($scope, static function (Connection $db) use ($scope, $kind, $id, $key): ?object {
            $row = $db->table('notifications.preferences')->useWritePdo()->where([
                'account_id' => $scope->accountId, 'user_id' => $scope->actorId,
                'company_id' => $scope->scopeId, 'category' => $key,
            ])->first(['digest_mode', 'quiet_hours_json']);
            if ($row === null) {
                return null;
            }
            $quiet = $row->quiet_hours_json === null ? [] : json_decode($row->quiet_hours_json, true, flags: JSON_THROW_ON_ERROR);
            if (($quiet['entity_type'] ?? $kind) !== $kind || ($quiet['entity_id'] ?? $id) !== $id) {
                return null;
            }
            $state = $quiet['state'] ?? null;
            if (!in_array($state, ['subscribed_manual', 'subscribed_participant', 'subscribed_muted', 'unsubscribed_revoked'], true)) {
                $state = null;
            }

            return (object) ['state' => $state, 'digest_mode' => $row->digest_mode];
        });
    }

    private static function publicMatrix(array $rows): array
    {
        $result = [];
        foreach ($rows as $item) {
            $row = (array) $item;
            if (str_starts_with($row['category'], 'sub_')) {
                continue;
            }
            $category = UpdateNotificationPreferenceAction::publicCategory($row['category']);
            $quiet = $row['quiet_hours_json'];
            if (is_string($quiet)) {
                $quiet = json_decode($quiet, true, flags: JSON_THROW_ON_ERROR);
            }
            if (is_array($quiet)) {
                $quiet = array_intersect_key($quiet, array_flip(['timezone', 'start_minute', 'end_minute']));
            }
            UpdateNotificationPreferenceAction::validateQuiet($quiet);
            $modes = $row['channel_modes'];
            if (is_string($modes)) {
                $modes = json_decode($modes, true, flags: JSON_THROW_ON_ERROR);
            }
            $modes = array_filter(array_intersect_key((array) $modes, array_flip(NotificationDeliveryPolicy::CHANNELS)),
                static fn ($mode): bool => in_array($mode, NotificationInput::MODES, true));
            $result[] = (object) ['category' => $category, 'digest_mode' => $row['digest_mode'],
                'quiet_hours_json' => $quiet, 'channel_modes' => (object) $modes];
        }

        return $result;
    }

    public static function matrixVersion(array $rows): string
    {
        return '"notification-policy-v3-'.hash('sha256', (new JcsCanonicalizer())->canonicalizeValue(self::publicMatrix($rows), zeroFloat: true)).'"';
    }

    private function lockMatrix(Connection $db, ScopeContext $scope): void
    {
        $key = 'notification_preferences:'.$scope->accountId.':'.$scope->actorId;
        if (!$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$key], false)) {
            throw new DomainProblem(ProblemCategory::Conflict, 'notifications.preference_conflict', 'Notification settings are being updated.');
        }
    }

    public function savePreference(ScopeContext $scope, string $category, string $mode, ?array $quiet): void
    {
        $this->run($scope, function (Connection $db) use ($scope, $category, $mode, $quiet): void {
            $this->lockMatrix($db, $scope);
            $db->table('notifications.preferences')->upsert([
                'account_id' => $scope->accountId, 'user_id' => $scope->actorId, 'company_id' => $scope->scopeId,
                'category' => $category, 'digest_mode' => $mode,
                'quiet_hours_json' => $quiet === null ? null : json_encode($quiet, JSON_THROW_ON_ERROR),
                'updated_at' => $db->raw('pg_catalog.clock_timestamp()'),
            ], ['user_id', 'category'], ['digest_mode', 'quiet_hours_json', 'updated_at']);
        });
    }

    public function saveMatrix(ScopeContext $scope, array $changes, string $expectedVersion, string $key, string $inputHash): array
    {
        return $this->run($scope, function (Connection $db) use ($scope, $changes, $expectedVersion, $key, $inputHash): array {
            foreach ($changes as $change) {
                UpdateNotificationPreferenceAction::publicCategory($change['category'] ?? null);
                if (!in_array($change['channel'] ?? null, NotificationDeliveryPolicy::CHANNELS, true)
                    || !in_array($change['mode'] ?? null, NotificationInput::MODES, true)) {
                    throw new \InvalidArgumentException('Invalid notification matrix cell.');
                }
            }
            $this->lockMatrix($db, $scope);
            $prior = $db->table('notifications.ntf_preference_commands')->useWritePdo()->where([
                'account_id' => $scope->accountId, 'user_id' => $scope->actorId, 'request_key' => $key,
            ])->first();
            if ($prior !== null) {
                if ($prior->company_id !== $scope->scopeId || $prior->role_id !== $scope->activeRoleId || !hash_equals($prior->input_hash, $inputHash)) {
                    throw new DomainProblem(ProblemCategory::Conflict, 'notifications.idempotency_conflict', 'Preference request key is already in use.', legacyCode: 'idempotency_conflict');
                }

                return self::publicMatrix(json_decode($prior->response_items, true, flags: JSON_THROW_ON_ERROR));
            }
            $matrix = $this->readMatrix($db, $scope);
            if (!hash_equals(self::matrixVersion($matrix), $expectedVersion)) {
                throw new DomainProblem(ProblemCategory::Conflict, 'notifications.preference_conflict', 'Notification settings have changed.');
            }
            $indexed = array_column($matrix, null, 'category');
            foreach ($changes as $change) {
                $category = $change['category'];
                $row = $indexed[$category] ?? (object) [
                    'category' => $category, 'digest_mode' => 'instant', 'channel_modes' => new stdClass(), 'quiet_hours_json' => null,
                ];
                $row->channel_modes->{$change['channel']} = $change['mode'];
                if (array_key_exists('quiet_hours_json', $change)) {
                    $row->quiet_hours_json = $change['quiet_hours_json'];
                }
                $indexed[$category] = $row;
                $db->table('notifications.preferences')->upsert([
                    'account_id' => $scope->accountId, 'user_id' => $scope->actorId, 'company_id' => $scope->scopeId,
                    'category' => $category, 'digest_mode' => $row->digest_mode,
                    'channel_modes' => json_encode($row->channel_modes, JSON_THROW_ON_ERROR),
                    'quiet_hours_json' => $row->quiet_hours_json === null ? null : json_encode($row->quiet_hours_json, JSON_THROW_ON_ERROR),
                    'updated_at' => $db->raw('pg_catalog.clock_timestamp()'),
                ], ['user_id', 'category'], ['channel_modes', 'quiet_hours_json', 'updated_at']);
            }

            $result = $this->readMatrix($db, $scope);
            $db->table('notifications.ntf_preference_commands')->insert([
                'account_id' => $scope->accountId, 'user_id' => $scope->actorId, 'company_id' => $scope->scopeId,
                'role_id' => $scope->activeRoleId, 'request_key' => $key, 'input_hash' => $inputHash,
                'response_items' => json_encode($result, JSON_THROW_ON_ERROR),
            ]);

            return $result;
        });
    }

    public function sendTest(ScopeContext $scope, string $channel, string $key, string $inputHash): string
    {
        [$id, $lease] = $this->run($scope, function (Connection $db) use ($scope, $channel, $key, $inputHash): array {
            $this->lockMatrix($db, $scope);
            $where = ['account_id' => $scope->accountId, 'company_id' => $scope->scopeId, 'user_id' => $scope->actorId, 'request_key' => $key];
            $prior = $db->table('notifications.ntf_test_intents')->useWritePdo()->where($where)->first();
            if ($prior !== null) {
                if ($prior->role_id !== $scope->activeRoleId || !hash_equals($prior->input_hash, $inputHash)) {
                    throw new DomainProblem(ProblemCategory::Conflict, 'notifications.idempotency_conflict', 'Test request key is already in use.', legacyCode: 'idempotency_conflict');
                }

                return [$prior->id, null];
            }
            $id = Uuid::uuid7()->toString();
            $lease = Uuid::uuid7()->toString();
            $db->table('notifications.ntf_test_intents')->insert($where + [
                'id' => $id, 'role_id' => $scope->activeRoleId, 'input_hash' => $inputHash,
                'channel' => $channel, 'state' => 'queued', 'lease_token' => $lease,
                'lease_expires_at' => $db->raw("pg_catalog.clock_timestamp() + interval '30 seconds'"),
            ]);

            return [$id, $lease];
        });
        if ($lease === null) {
            $this->testStatus($scope, $id);
        } else {
            $this->completeTest($scope, $id, $channel, $lease, true);
        }

        return $id;
    }

    public function testStatus(ScopeContext $scope, string $id): ?string
    {
        $intent = $this->run($scope, function (Connection $db) use ($scope, $id): ?object {
            $query = $db->table('notifications.ntf_test_intents')->useWritePdo()->where($this->testIdentity($scope, $id));
            $row = (clone $query)->first(['state', 'channel']);
            if ($row === null || $row->state === 'delivered') {
                return $row;
            }
            // Only a new fence may reconcile an expired sender. A lookup can never send.
            $lease = Uuid::uuid7()->toString();
            $claimed = $query->where('state', '<>', 'delivered')
                ->whereRaw('(lease_expires_at IS NULL OR lease_expires_at <= pg_catalog.clock_timestamp())')
                ->update(['lease_token' => $lease, 'lease_expires_at' => $db->raw("pg_catalog.clock_timestamp() + interval '30 seconds'")]);
            if ($claimed === 1) {
                $row->lease = $lease;
            }

            return $row;
        });
        if (!isset($intent->lease)) {
            return $intent?->state;
        }

        return $this->completeTest($scope, $id, $intent->channel, $intent->lease, false);
    }

    private function testIdentity(ScopeContext $scope, string $id): array
    {
        return [
            'id' => $id, 'account_id' => $scope->accountId, 'company_id' => $scope->scopeId,
            'user_id' => $scope->actorId, 'role_id' => $scope->activeRoleId,
        ];
    }

    private function completeTest(ScopeContext $scope, string $id, string $channel, string $lease, bool $send): string
    {
        $transport = $this->app->make(IsolatedNotificationTestTransport::class);
        try {
            $confirmed = $send
                ? $transport->deliver($scope, $channel, $id)
                : $transport->acknowledged($scope, $channel, $id);
        } catch (\Throwable) {
            $confirmed = false;
        }
        $state = $confirmed ? 'delivered' : 'uncertain';

        return $this->run($scope, function (Connection $db) use ($scope, $id, $lease, $state): string {
            $where = $this->testIdentity($scope, $id);
            $settled = $this->app->make(\FlexChassis\Kernel\Database\StateMachineSqlGuard::class)->runGuarded(
                'notifications.test_intent', ['notifications.ntf_test_intents'],
                static fn (): int => $db->table('notifications.ntf_test_intents')->where($where)
                    ->where('lease_token', $lease)->where('state', '<>', 'delivered')
                    ->whereRaw('lease_expires_at > pg_catalog.clock_timestamp()')
                    ->update(['state' => $state, 'lease_token' => null, 'lease_expires_at' => null]),
                $db, gucName: 'flexcrm.fsm_guard_token',
            );

            return $settled === 1 ? $state : 'uncertain';
        });
    }

    public function dueDigest(ScopeContext $scope): array
    {
        return $this->run($scope, function (Connection $db) use ($scope): array {
            $account = $scope->accountId;
            $cursors = $db->table('notifications.ntf_digest_scan_cursor')->useWritePdo()->where('account_id', $account);
            $cursor = (clone $cursors)->lock('for update skip locked')->first();
            if ($cursor === null) {
                // Distinguish a busy cursor from the first scan without waiting on a concurrent insert.
                if ($cursors->exists() || !$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                    ['notification_digest_cursor:'.$account], false)) {
                    return [];
                }
                $cursor = $db->selectOne(<<<'SQL'
                    INSERT INTO notifications.ntf_digest_scan_cursor (account_id, last_notice_id, updated_at)
                    VALUES (?, NULL, pg_catalog.clock_timestamp()) ON CONFLICT (account_id) DO NOTHING
                    RETURNING last_notice_id
                    SQL, [$account], false);
                if ($cursor === null) {
                    return [];
                }
            }

            $query = self::digestRows($db, $account)
                ->leftJoin('notifications.ntf_email_intents as i', static fn ($join) => $join
                    ->on('i.account_id', 'n.account_id')->on('i.company_id', 'n.company_id')
                    ->on('i.user_id', 'n.recipient_id')->on('i.notice_id', 'n.id')
                    ->on('i.source_id', 'n.latest_source_event_id'))
                ->addSelect('i.operation_id')->whereNull('i.operation_id')
                ->whereRaw("(i.id IS NULL OR (i.state = 'deferred' AND i.retry_at <= pg_catalog.clock_timestamp()))")
                ->orderBy('n.id')->limit(500);
            $rows = $cursor->last_notice_id === null ? $query->get() : (clone $query)->where('n.id', '>', $cursor->last_notice_id)->get();
            if ($rows->isEmpty() && $cursor->last_notice_id !== null) {
                $rows = $query->get();
            }
            if ($rows->isEmpty()) {
                return [];
            }

            $now = new DateTimeImmutable();
            $due = [];
            $last = $this->appendDigestRows($db, $account, $rows->all(), $now, $due);
            $cursors->update(['last_notice_id' => $due === [] ? $last : $due[0]->id, 'updated_at' => $db->raw('pg_catalog.clock_timestamp()')]);

            if ($due && count($due) < 100) {
                // Complete a window split across scan pages without moving the account cursor past unseen notices.
                $first = $due[0];
                $more = $query->where('n.company_id', $first->company_id)->where('n.recipient_id', $first->recipient_id)
                    ->whereNotIn('n.id', $rows->pluck('id')->all())
                    ->whereRaw(<<<'SQL'
                        n.updated_at < pg_catalog.to_timestamp(?::double precision)
                        AND n.updated_at >= pg_catalog.to_timestamp(?::double precision) -
                            CASE WHEN coalesce(p.channel_modes->>'email', p.digest_mode) = 'daily'
                                 THEN interval '24 hours' ELSE interval '1 hour' END
                        SQL, [$first->window_key, $first->window_key])
                    ->get();
                $this->appendDigestRows($db, $account, $more->all(), $now, $due);
            }

            return $due;
        }, worker: true);
    }

    /**
     * @param list<stdClass> $rows
     * @param list<stdClass> $due
     * @return ?string Last examined notice in this page, including muted and deferred rows.
     */
    private function appendDigestRows(Connection $db, string $account, array $rows, DateTimeImmutable $now, array &$due): ?string
    {
        $muted = $this->digestMutes($db, $account, $rows);
        $last = null;
        foreach ($rows as $row) {
            $last = $row->id;
            if ($due && ($row->company_id !== $due[0]->company_id || $row->recipient_id !== $due[0]->recipient_id)) {
                continue;
            }
            if (!$this->digestEligible($row, $now, isset($muted[$row->id]))
                || ($due && $row->window_key !== $due[0]->window_key)) {
                continue;
            }
            $due[] = $row;
            if (count($due) === 100) {
                break;
            }
        }

        return $last;
    }

    private static function digestRows(Connection $db, string $account): \Illuminate\Database\Query\Builder
    {
        return $db->table('notifications.notifications as n')->useWritePdo()
            ->select(['n.id', 'n.account_id', 'n.company_id', 'n.recipient_id', 'n.latest_source_event_id',
                'n.category', 'n.payload_json', 'n.created_at', 'n.updated_at', 'p.digest_mode', 'p.quiet_hours_json', 'p.channel_modes'])
            ->leftJoin('notifications.preferences as p', static fn ($join) => $join
                ->on('p.account_id', 'n.account_id')->on('p.user_id', 'n.recipient_id')->on('p.category', 'n.category'))
            ->where('n.account_id', $account)->whereNotNull('n.company_id')
            ->whereNull('n.read_at')->whereNull('n.emailed_at')->where('n.is_mandatory_immediate', false)
            ->whereRaw("(n.digest_due_at IS NOT NULL OR pg_catalog.jsonb_exists(p.channel_modes, 'email'))")
            ->whereRaw("coalesce(p.channel_modes->>'email', p.digest_mode, 'instant') <> 'off'");
    }

    /** @return array<string, true> Notice IDs muted for the corresponding recipient. */
    private function digestMutes(Connection $db, string $account, array $rows): array
    {
        $targets = [];
        $scopes = $this->app->make(\FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope::class);
        foreach ($rows as $row) {
            $target = $scopes->target($row->payload_json);
            if ($target !== null) {
                $targets[] = ['id' => $row->id, 'user_id' => $row->recipient_id,
                    'category' => 'sub_'.substr(hash('sha256', $target->type.':'.$target->id), 0, 32)];
            }
        }
        if (!$targets) {
            return [];
        }
        $matches = $db->select(<<<'SQL'
            SELECT t.id FROM pg_catalog.jsonb_to_recordset(?::jsonb) AS t(id uuid, user_id uuid, category text)
            JOIN notifications.preferences p ON p.account_id = ? AND p.user_id = t.user_id AND p.category = t.category
            WHERE p.digest_mode = 'off'
            SQL, [json_encode($targets, JSON_THROW_ON_ERROR), $account], false);

        return array_fill_keys(array_column($matches, 'id'), true);
    }

    private function digestEligible(stdClass $row, DateTimeImmutable $now, bool $muted): bool
    {
        $preference = $row->digest_mode === null ? null : (object) [
            'digest_mode' => $row->digest_mode,
            'quiet_hours_json' => $row->quiet_hours_json === null ? null : json_decode($row->quiet_hours_json, true, flags: JSON_THROW_ON_ERROR),
            'channel_modes' => json_decode($row->channel_modes, flags: JSON_THROW_ON_ERROR),
        ];
        $updated = new DateTimeImmutable($row->updated_at);
        $decision = $this->policy->decide($row->category, 'email', $now, $preference,
            $this->policy->available('email'), $muted, createdAt: $updated);
        if (!in_array($decision['mode'], ['instant', 'hourly', 'daily'], true)) {
            return false;
        }
        $row->delivery_mode = $decision['mode'];
        $row->window_key = $this->policy->windowEnd($updated, $row->delivery_mode)->format('U');
        unset($row->digest_mode, $row->quiet_hours_json, $row->channel_modes);

        return true;
    }

    public function currentDigest(ScopeContext $scope, array $items): array
    {
        if (!$items || !array_is_list($items) || count($items) > 100) {
            return [];
        }
        $work = function (Connection $db) use ($scope, $items): array {
            // Release any partial NOWAIT locks on contention without aborting the caller's freeze transaction.
            try {
                return $db->transaction(fn (): array => $this->lockedDigest($db, $scope->accountId, $items));
            } catch (\PDOException $error) {
                if (($error->errorInfo[0] ?? null) !== '55P03') {
                    throw $error;
                }

                return [];
            } catch (DomainProblem $problem) {
                if ($problem->httpStatus() !== 409) {
                    throw $problem;
                }

                return [];
            }
        };
        $db = $this->database->connection('pgsql');
        if (!\FlexChassis\Kernel\Database\TransactionState::isOpen($db)) {
            return $this->run($scope, $work, worker: true);
        }
        $active = $this->app->make(\FlexChassis\Runtime\TenantSqlGuard::class)->activeContextOrNull($db);
        $pdo = $db->getRawPdo();
        if (!$scope->verifyBinding || $scope->binding === null || !$scope->scopeMode->isSystem()
            || $scope->gucPrefix !== 'flexcrm' || $scope->scopeGucNoun !== 'company'
            || $db->getConfig('username') !== 'messenger_worker' || !$pdo instanceof \PDO || !$pdo->inTransaction()
            || !$active?->matchesTransactionIdentity($scope)) {
            throw new LogicException('A matching verified digest worker transaction is required.');
        }

        return $work($db);
    }

    private function lockedDigest(Connection $db, string $account, array $items): array
    {
        $first = $items[0];
        $ids = [];
        foreach ($items as $item) {
            if (!$item instanceof stdClass || $item->account_id !== $account || $item->company_id !== $first->company_id
                || $item->recipient_id !== $first->recipient_id || $item->window_key !== $first->window_key || isset($ids[$item->id])) {
                return [];
            }
            $ids[$item->id] = true;
        }
        // Coordinate with lockMatrix, including creation of previously missing preferences or mute rows.
        if (!$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock_shared(pg_catalog.hashtextextended(?, 0))',
            ['notification_preferences:'.$account.':'.$first->recipient_id], false)) {
            return [];
        }
        $rows = self::digestRows($db, $account)->where('n.company_id', $first->company_id)
            ->where('n.recipient_id', $first->recipient_id)->whereIn('n.id', array_keys($ids))
            ->orderBy('n.id')->lock('for share of n nowait')->get()->keyBy('id');
        $muted = $this->digestMutes($db, $account, $rows->all());
        $now = new DateTimeImmutable();
        $current = [];
        foreach ($items as $item) {
            $row = $rows->get($item->id);
            if ($row !== null && $row->latest_source_event_id === $item->latest_source_event_id
                && $row->category === $item->category && $row->payload_json === $item->payload_json
                && $row->updated_at === $item->updated_at && $this->digestEligible($row, $now, isset($muted[$row->id]))
                && $row->window_key === $item->window_key && $row->delivery_mode === $item->delivery_mode) {
                $current[] = $row;
            }
        }

        return $current;
    }

    public function markEmailed(ScopeContext $scope, array $items): int
    {
        return $this->run($scope, static fn (Connection $db): int => $db->affectingStatement(<<<'SQL'
            UPDATE notifications.notifications AS n SET emailed_at = pg_catalog.clock_timestamp()
            FROM pg_catalog.jsonb_to_recordset(?::jsonb) AS sent(id uuid, latest_source_event_id uuid, company_id uuid, recipient_id uuid)
            WHERE n.account_id = ? AND n.id = sent.id AND n.latest_source_event_id = sent.latest_source_event_id
                AND n.company_id = sent.company_id AND n.recipient_id = sent.recipient_id
                AND n.emailed_at IS NULL AND n.read_at IS NULL AND NOT n.is_mandatory_immediate
            SQL, [json_encode($items, JSON_THROW_ON_ERROR), $scope->accountId]), worker: true);
    }

    private function run(ScopeContext $scope, Closure $work, bool $worker = false): mixed
    {
        $db = $this->database->connection('pgsql');
        $role = $worker ? 'messenger_worker' : 'messenger_runtime';
        if (!$scope->verifyBinding || $scope->binding === null || $scope->gucPrefix !== 'flexcrm'
            || $scope->scopeGucNoun !== 'company' || $scope->scopeMode->isSystem() !== $worker
            || (!$worker && ($scope->actorId === null || $scope->scopeId === null))
            || $db->getConfig('username') !== $role) {
            throw new LogicException('A verified Comms notification transaction is required.');
        }

        return $worker
            ? $this->runtime->run($db, $scope, $work)
            : $this->transaction->run($scope, $work);
    }
}
