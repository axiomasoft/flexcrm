<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexCrm\Modules\Notifications\Application\Ports\ChannelVersions;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeIntents;
use FlexCrm\Modules\Notifications\Domain\RealtimeIntent;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use stdClass;

final readonly class PgRealtimeIntents implements RealtimeIntents
{
    public function __construct(
        private DatabaseManager $database,
        private SafeTenantRuntime $runtime,
        private ChannelVersions $versions,
        private StateMachineSqlGuard $guard = new StateMachineSqlGuard(),
        private ?NotificationProcessScope $scopes = null,
        private ?EntityAclAuthority $authority = null,
        private ?NotificationDeliveryPolicy $policy = null,
    ) {}

    public function claim(ScopeContext $scope, bool $notification, bool $reconcile): ?RealtimeIntent
    {
        $waiting = $reconcile ? 'uncertain' : 'pending';
        $order = $notification ? 'is_mandatory_immediate DESC,' : "(disposition = 'clear') DESC,";
        $row = $this->run($scope, fn (Connection $db) => $this->transition(
            $db, $notification, static fn (string $table, string $state) => $db->selectOne(
                "WITH next AS (
                    SELECT id FROM {$table}
                    WHERE {$state} = ? AND available_at <= pg_catalog.clock_timestamp()
                    ORDER BY {$order} available_at, id
                    LIMIT 1 FOR UPDATE SKIP LOCKED
                )
                UPDATE {$table} AS intent
                SET {$state} = 'submitting',
                    attempts = LEAST(intent.attempts + 1, 30000)::smallint,
                    lease_token = pg_catalog.uuidv7(),
                    lease_expires_at = pg_catalog.clock_timestamp() + interval '30 seconds'
                FROM next WHERE intent.id = next.id RETURNING intent.*",
                [$waiting], false,
            ),
        ));
        if (!$row instanceof stdClass) {
            return null;
        }

        return new RealtimeIntent($row->id, $row->lease_token, $notification, $row->account_id, $row->recipient_id,
            $row->source_event_id, $row->company_id, $row->event_name, $notification ? $row->delivery_mode : $row->disposition,
            $row->space ?? null, $row->chatom_channel_id ?? null, isset($row->acl_version) ? (int) $row->acl_version : null);
    }

    public function canPublish(ScopeContext $scope, RealtimeIntent $intent): bool
    {
        return $this->run($scope, function (Connection $db) use ($intent): bool {
            [$table, $state] = self::table($db, $intent->notification);
            $exists = $db->selectOne(
                "SELECT 1 FROM {$table}
                 WHERE id = ? AND lease_token = ? AND {$state} = 'submitting'
                   AND lease_expires_at > pg_catalog.clock_timestamp()
                   AND expires_at > pg_catalog.clock_timestamp()
                 LIMIT 1",
                [$intent->id, $intent->lease],
                false,
            ) !== null;
            if (!$exists || $intent->space === null || $intent->channel === null) {
                return $exists;
            }
            $current = $this->versions->current($intent->space, $intent->channel);

            return $intent->event === 'comms.channel.rotated'
                ? $current !== null && $intent->version !== null && $current > $intent->version
                : $current !== null && $current === $intent->version;
        });
    }

    public function notificationDecision(ScopeContext $scope, RealtimeIntent $intent): array
    {
        if (!$intent->notification || $intent->account !== $scope->accountId || $intent->company === null) {
            return ['state' => 'stale', 'nextAt' => null];
        }
        // A company broadcast has no single recipient proof; it cannot use the private notification delivery path.
        if ($intent->delivery !== 'user_private') {
            return ['state' => 'revoked', 'nextAt' => null];
        }
        if ($this->scopes === null || $this->authority === null || $this->policy === null) {
            return $this->retryDecision();
        }
        $initial = $this->notificationSnapshot($scope, $intent);
        if ($initial === null) {
            return ['state' => 'stale', 'nextAt' => null];
        }
        $decision = $this->policyDecision($initial);
        if ($decision['state'] !== 'ready') {
            return $decision;
        }
        $access = $this->scopes->verifiedRecipient($this->database, $this->runtime, $scope, $intent->company, $intent->recipient);
        if ($access === null) {
            return $this->retryDecision();
        }
        // Owner I/O runs after the bound worker and recipient transactions have committed.
        $allowed = $this->ownerDecision($access, $initial);
        if ($allowed !== true) {
            return $allowed === false ? ['state' => 'revoked', 'nextAt' => null] : $this->retryDecision();
        }
        $currentAccess = $this->scopes->verifiedRecipient($this->database, $this->runtime, $scope, $intent->company, $intent->recipient);
        if ($currentAccess === null || !$currentAccess->scope->matchesTransactionIdentity($access->scope)) {
            return $this->retryDecision();
        }
        $allowed = $this->ownerDecision($currentAccess, $initial);
        if ($allowed !== true) {
            return $allowed === false ? ['state' => 'revoked', 'nextAt' => null] : $this->retryDecision();
        }
        // Verify the exact notice version, lease and latest policy after the external owner check.
        $current = $this->notificationSnapshot($scope, $intent);
        if ($current === null) {
            return ['state' => 'stale', 'nextAt' => null];
        }
        if ($current->notice_id !== $initial->notice_id || $current->updated_at !== $initial->updated_at
            || $current->payload_json !== $initial->payload_json) {
            return $this->retryDecision();
        }
        $decision = $this->policyDecision($current);
        if ($decision['state'] === 'ready' && new DateTimeImmutable($current->expires_at) <= new DateTimeImmutable()) {
            return ['state' => 'stale', 'nextAt' => null];
        }

        return $decision;
    }

    public function deferNotification(ScopeContext $scope, RealtimeIntent $intent, DateTimeImmutable $nextAt, bool $reconcile): bool
    {
        if (!$intent->notification || $intent->account !== $scope->accountId) {
            throw new LogicException('Only a scoped notification may be deferred.');
        }

        return $this->run($scope, fn (Connection $db): bool => $this->transition(
            $db, true, static fn (string $table, string $state): bool => $db->affectingStatement(
                "UPDATE {$table} SET {$state} = ?, lease_token = NULL, lease_expires_at = NULL,
                    available_at = greatest(?::timestamptz, pg_catalog.clock_timestamp()),
                    expires_at = greatest(?::timestamptz, pg_catalog.clock_timestamp()) + interval '5 minutes'
                 WHERE id = ? AND account_id = ? AND recipient_id = ? AND company_id = ? AND source_event_id = ?
                   AND lease_token = ? AND {$state} = 'submitting' AND lease_expires_at > pg_catalog.clock_timestamp()",
                [$reconcile ? 'uncertain' : 'pending', $nextAt->format(DATE_ATOM), $nextAt->format(DATE_ATOM),
                    $intent->id, $intent->account, $intent->recipient, $intent->company, $intent->sourceEvent, $intent->lease],
            ) === 1,
        ));
    }

    private function notificationSnapshot(ScopeContext $scope, RealtimeIntent $intent): ?object
    {
        return $this->run($scope, function (Connection $db) use ($intent): ?object {
            [$table, $state] = self::table($db, true);
            $notice = $db->selectOne(
                "SELECT n.id AS notice_id, n.category, n.payload_json, n.updated_at, n.is_mandatory_immediate,
                    i.expires_at, p.digest_mode, p.channel_modes, p.quiet_hours_json
                 FROM {$table} i
                 JOIN notifications.notifications n ON n.account_id = i.account_id AND n.company_id = i.company_id
                     AND n.recipient_id = i.recipient_id AND n.latest_source_event_id = i.source_event_id
                 LEFT JOIN notifications.preferences p ON p.account_id = n.account_id AND p.user_id = n.recipient_id AND p.category = n.category
                 WHERE i.id = ? AND i.account_id = ? AND i.company_id = ? AND i.recipient_id = ? AND i.source_event_id = ?
                     AND i.event_name = ? AND i.delivery_mode = ? AND i.lease_token = ? AND i.{$state} = 'submitting'
                     AND i.lease_expires_at > pg_catalog.clock_timestamp() AND n.read_at IS NULL
                 LIMIT 1",
                [$intent->id, $intent->account, $intent->company, $intent->recipient, $intent->sourceEvent,
                    $intent->event, $intent->delivery, $intent->lease], false,
            );
            if ($notice === null) {
                return null;
            }
            $target = $this->scopes->target($notice->payload_json);
            $notice->muted = false;
            if ($target !== null) {
                $muteKey = 'sub_'.substr(hash('sha256', $target->type.':'.$target->id), 0, 32);
                $notice->muted = $db->table('notifications.preferences')->useWritePdo()->where([
                    'account_id' => $intent->account, 'user_id' => $intent->recipient, 'category' => $muteKey, 'digest_mode' => 'off',
                ])->exists();
            }
            $notice->preference = $notice->digest_mode === null ? null : (object) [
                'digest_mode' => $notice->digest_mode,
                'channel_modes' => json_decode($notice->channel_modes, flags: JSON_THROW_ON_ERROR),
                'quiet_hours_json' => $notice->quiet_hours_json === null ? null : json_decode($notice->quiet_hours_json, true, flags: JSON_THROW_ON_ERROR),
            ];

            return $notice;
        });
    }

    private function policyDecision(object $notice): array
    {
        $decision = $this->policy->decide($notice->category, 'in_app', new DateTimeImmutable(), $notice->preference,
            $this->policy->available('in_app'), $notice->muted, $notice->is_mandatory_immediate,
            createdAt: new DateTimeImmutable($notice->updated_at));

        return match ($decision['mode']) {
            'off' => ['state' => 'revoked', 'nextAt' => null],
            'deferred' => ['state' => 'deferred', 'nextAt' => $decision['nextAt']],
            default => ['state' => 'ready', 'nextAt' => null],
        };
    }

    private function ownerDecision(\FlexCrm\Modules\Messenger\Domain\MessengerAccess $access, object $notice): ?bool
    {
        // Mandatory account notices with no object reference are recipient-scoped by themselves.
        if (($notice->is_mandatory_immediate || NotificationInput::mandatory($notice->category))
            && json_decode($notice->payload_json, true, flags: JSON_THROW_ON_ERROR) === []) {
            return true;
        }

        return $this->scopes->permitted($this->authority, $access, $notice->payload_json);
    }

    private function retryDecision(): array
    {
        return ['state' => 'deferred', 'nextAt' => (new DateTimeImmutable('+30 seconds'))->format(DATE_ATOM)];
    }

    public function finish(ScopeContext $scope, RealtimeIntent $intent, string $outcome): bool
    {
        if ($outcome === 'sent') {
            $outcome = $intent->notification ? 'completed' : 'published';
        }
        if (!in_array($outcome, ['completed', 'published', 'uncertain', 'expired_stale', 'dead_letter'], true)
            && !($intent->notification && $outcome === 'revoked')) {
            throw new LogicException('Invalid intent settlement.');
        }

        $bindingSql = '';
        $bindings = [$outcome, $intent->id, $intent->lease];
        if ($intent->notification) {
            $bindingSql = ' AND account_id = ? AND company_id IS NOT DISTINCT FROM ?::uuid AND recipient_id = ? AND source_event_id = ?';
            $bindings = [...$bindings, $intent->account, $intent->company, $intent->recipient, $intent->sourceEvent];
        }

        return $this->run($scope, fn (Connection $db): bool => $this->transition(
            $db, $intent->notification, static fn (string $table, string $state): bool => $db->affectingStatement(
                "UPDATE {$table}
                 SET {$state} = ?, lease_token = NULL, lease_expires_at = NULL,
                     available_at = pg_catalog.clock_timestamp()
                         + (pg_catalog.power(2, LEAST(attempts, 8))::int * interval '1 second')
                 WHERE id = ? AND lease_token = ? AND {$state} = 'submitting'
                   AND lease_expires_at > pg_catalog.clock_timestamp(){$bindingSql}",
                $bindings,
            ) === 1,
        ));
    }

    public function expireLeases(ScopeContext $scope): int
    {
        return $this->run($scope, function (Connection $db): int {
            $count = 0;
            foreach ([false, true] as $notification) {
                $count += $this->transition($db, $notification, static fn (string $table, string $state): int =>
                    $db->affectingStatement("WITH abandoned AS (
                        SELECT id FROM {$table} WHERE {$state} = 'submitting'
                        AND lease_expires_at <= pg_catalog.clock_timestamp()
                        ORDER BY lease_expires_at, id LIMIT 100 FOR UPDATE SKIP LOCKED
                    )
                    UPDATE {$table} AS intent SET {$state} = 'uncertain', lease_token = NULL, lease_expires_at = NULL
                    FROM abandoned WHERE intent.id = abandoned.id"),
                );
            }

            return $count;
        });
    }

    private function run(ScopeContext $scope, Closure $work): mixed
    {
        $db = $this->database->connection('pgsql');
        if (!$scope->verifyBinding || $scope->binding === null || $scope->gucPrefix !== 'flexcrm'
            || $scope->scopeGucNoun !== 'company' || !$scope->scopeMode->isSystem()
            || $db->getConfig('username') !== 'messenger_worker') {
            throw new LogicException('Realtime intents require the bound Comms worker.');
        }

        return $this->runtime->run($db, $scope, fn () => $work($db));
    }

    /** @param Closure(string, string): mixed $statement */
    private function transition(Connection $db, bool $notification, Closure $statement): mixed
    {
        [$table, $state] = self::table($db, $notification);

        return $this->guard->runGuarded(
            $notification ? 'notifications.realtime_delivery_intent' : 'messenger.realtime_publish_intent',
            [$table], static fn () => $statement($table, $state), $db, gucName: 'flexcrm.fsm_guard_token',
        );
    }

    /** @return array{string, string} */
    private static function table(Connection $db, bool $notification): array
    {
        [$schema, $current, $previous, $state] = $notification
            ? ['notifications', 'realtime_delivery_intents', 'ntf_realtime_delivery_intents', 'state']
            : ['messenger', 'realtime_publish_intents', 'msg_realtime_publish_intents', 'status'];
        // A compatibility view must never stand in for the physical transition target.
        $relations = $db->select(<<<'SQL'
            SELECT c.relname FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = ? AND c.relkind IN ('r', 'p') AND c.relname IN (?, ?)
            SQL, [$schema, $current, $previous], false);
        $physical = array_column($relations, 'relname');
        foreach ([$current, $previous] as $name) {
            if (in_array($name, $physical, true)) {
                return [$schema.'.'.$name, $state];
            }
        }

        throw new LogicException('Missing physical realtime intent table.');
    }
}
