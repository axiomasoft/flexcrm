<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use Closure;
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

    public function finish(ScopeContext $scope, RealtimeIntent $intent, string $outcome): bool
    {
        if ($outcome === 'sent') {
            $outcome = $intent->notification ? 'completed' : 'published';
        }
        if (!in_array($outcome, ['completed', 'published', 'uncertain', 'expired_stale', 'dead_letter'], true)) {
            throw new LogicException('Invalid intent settlement.');
        }

        return $this->run($scope, fn (Connection $db): bool => $this->transition(
            $db, $intent->notification, static fn (string $table, string $state): bool => $db->affectingStatement(
                "UPDATE {$table}
                 SET {$state} = ?, lease_token = NULL, lease_expires_at = NULL,
                     available_at = pg_catalog.clock_timestamp()
                         + (pg_catalog.power(2, LEAST(attempts, 8))::int * interval '1 second')
                 WHERE id = ? AND lease_token = ? AND {$state} = 'submitting'
                   AND lease_expires_at > pg_catalog.clock_timestamp()",
                [$outcome, $intent->id, $intent->lease],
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
