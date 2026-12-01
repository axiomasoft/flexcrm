<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use Closure;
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
    ) {}

    public function claim(ScopeContext $scope, bool $notification, bool $reconcile): ?RealtimeIntent
    {
        [$table, $state] = self::table($notification);
        $waiting = $reconcile ? 'uncertain' : 'pending';
        $order = $notification ? 'is_mandatory_immediate DESC,' : "(disposition = 'clear') DESC,";
        $row = $this->run($scope, static fn (Connection $db) => $db->selectOne(
            "WITH next AS (
                SELECT id FROM {$table}
                WHERE {$state} = ? AND available_at <= pg_catalog.clock_timestamp()
                ORDER BY {$order} available_at, id
                LIMIT 1 FOR UPDATE SKIP LOCKED
            )
            UPDATE {$table} AS intent
            SET {$state} = 'submitting',
                attempts = pg_catalog.least(intent.attempts + 1, 30000)::smallint,
                lease_token = pg_catalog.uuidv7(),
                lease_expires_at = pg_catalog.clock_timestamp() + interval '30 seconds'
            FROM next WHERE intent.id = next.id RETURNING intent.*",
            [$waiting], false,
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
        [$table, $state] = self::table($intent->notification);

        return $this->run($scope, function (Connection $db) use ($table, $state, $intent): bool {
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
        [$table, $state] = self::table($intent->notification);
        if ($outcome === 'sent') {
            $outcome = $intent->notification ? 'completed' : 'published';
        }
        if (!in_array($outcome, ['completed', 'published', 'uncertain', 'expired_stale', 'dead_letter'], true)) {
            throw new LogicException('Invalid intent settlement.');
        }

        return $this->run($scope, static fn (Connection $db): bool => $db->affectingStatement(
            "UPDATE {$table}
             SET {$state} = ?, lease_token = NULL, lease_expires_at = NULL,
                 available_at = pg_catalog.clock_timestamp()
                     + (pg_catalog.least(300, pg_catalog.power(2, pg_catalog.least(attempts, 8))::int) * interval '1 second')
             WHERE id = ? AND lease_token = ? AND {$state} = 'submitting'
               AND lease_expires_at > pg_catalog.clock_timestamp()",
            [$outcome, $intent->id, $intent->lease],
        ) === 1);
    }

    public function expireLeases(ScopeContext $scope): int
    {
        return $this->run($scope, static function (Connection $db): int {
            $count = 0;
            foreach ([false, true] as $notification) {
                [$table, $state] = self::table($notification);
                $count += $db->affectingStatement("WITH abandoned AS (
                    SELECT id FROM {$table} WHERE {$state} = 'submitting'
                    AND lease_expires_at <= pg_catalog.clock_timestamp()
                    ORDER BY lease_expires_at, id LIMIT 100 FOR UPDATE SKIP LOCKED
                )
                UPDATE {$table} AS intent SET {$state} = 'uncertain', lease_token = NULL, lease_expires_at = NULL
                FROM abandoned WHERE intent.id = abandoned.id");
            }

            return $count;
        });
    }

    private function run(ScopeContext $scope, Closure $work): mixed
    {
        $db = $this->database->connection('pgsql');
        if (!$scope->verifyBinding || $scope->binding === null || $scope->gucPrefix !== 'flexcrm'
            || $scope->scopeGucNoun !== 'company' || !$scope->scopeMode->isSystem()
            || $db->getConfig('username') !== 'comms_social_worker') {
            throw new LogicException('Realtime intents require the bound Comms worker.');
        }

        return $this->runtime->run($db, $scope, fn () => $work($db));
    }

    /** @return array{string, string} */
    private static function table(bool $notification): array
    {
        return $notification ? ['audit.ntf_realtime_delivery_intents', 'state'] : ['comms.msg_realtime_publish_intents', 'status'];
    }
}
