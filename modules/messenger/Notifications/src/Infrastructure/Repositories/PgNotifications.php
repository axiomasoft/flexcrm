<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgMessengerTransaction;
use FlexCrm\Modules\Notifications\Application\Dtos\ReadActionInboxInput;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use stdClass;

final readonly class PgNotifications implements Notifications
{
    public function __construct(
        private DatabaseManager $database,
        private SafeTenantRuntime $runtime,
        private PgMessengerTransaction $transaction,
        private ReadActionInboxRepository $inbox,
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
        return $this->run($scope, fn (Connection $db): array => $this->inbox->page($db, $scope, $input));
    }

    public function inboxEntry(ScopeContext $scope, string $id): ?stdClass
    {
        return $this->run($scope, fn (Connection $db): ?stdClass => $this->inbox->entry($db, $scope, $id));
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
        return $this->run($scope, static function (Connection $db) use ($scope): array {
            $rows = $db->table('notifications.ntf_preferences')->useWritePdo()->where('user_id', $scope->actorId)->orderBy('category')
                ->get(['category', 'digest_mode', 'quiet_hours_json'])->all();
            foreach ($rows as $row) {
                $row->quiet_hours_json = $row->quiet_hours_json === null ? null : json_decode($row->quiet_hours_json, true, flags: JSON_THROW_ON_ERROR);
            }

            return $rows;
        });
    }

    public function savePreference(ScopeContext $scope, string $category, string $mode, ?array $quiet): void
    {
        $this->run($scope, static function (Connection $db) use ($scope, $category, $mode, $quiet): void {
            $db->table('notifications.ntf_preferences')->upsert([
                'account_id' => $scope->accountId, 'user_id' => $scope->actorId, 'company_id' => $scope->scopeId,
                'category' => $category, 'digest_mode' => $mode,
                'quiet_hours_json' => $quiet === null ? null : json_encode($quiet, JSON_THROW_ON_ERROR),
                'updated_at' => $db->raw('pg_catalog.clock_timestamp()'),
            ], ['user_id', 'category'], ['company_id', 'digest_mode', 'quiet_hours_json', 'updated_at']);
        });
    }

    public function dueDigest(ScopeContext $scope): array
    {
        return $this->run($scope, static fn (Connection $db): array => $db->select(<<<'SQL'
            WITH due AS (
                SELECT n.id, n.recipient_id, n.latest_source_event_id, n.category
                FROM notifications.ntf_notifications n
                LEFT JOIN notifications.ntf_preferences p ON p.user_id = n.recipient_id AND p.category = n.category
                CROSS JOIN LATERAL (
                    SELECT extract(hour FROM (now() AT TIME ZONE coalesce(p.quiet_hours_json->>'timezone', 'UTC')))::int * 60
                        + extract(minute FROM (now() AT TIME ZONE coalesce(p.quiet_hours_json->>'timezone', 'UTC')))::int AS minute,
                        (p.quiet_hours_json->>'start_minute')::int AS quiet_start,
                        (p.quiet_hours_json->>'end_minute')::int AS quiet_end
                ) quiet
                WHERE n.read_at IS NULL AND n.emailed_at IS NULL AND NOT n.is_mandatory_immediate
                  AND n.digest_due_at <= now() AND coalesce(p.digest_mode, 'instant') <> 'off'
                  AND NOT coalesce((quiet_start < quiet_end AND minute >= quiet_start AND minute < quiet_end)
                    OR (quiet_start > quiet_end AND (minute >= quiet_start OR minute < quiet_end)), false)
            )
            SELECT * FROM due WHERE recipient_id = (SELECT recipient_id FROM due ORDER BY id LIMIT 1)
            ORDER BY id LIMIT 100
            SQL, [], false), worker: true);
    }

    public function markEmailed(ScopeContext $scope, array $items): int
    {
        return $this->run($scope, static fn (Connection $db): int => $db->affectingStatement(<<<'SQL'
            UPDATE notifications.ntf_notifications AS n SET emailed_at = pg_catalog.clock_timestamp()
            FROM pg_catalog.jsonb_to_recordset(?::jsonb) AS sent(id uuid, latest_source_event_id uuid)
            WHERE n.id = sent.id AND n.latest_source_event_id = sent.latest_source_event_id
                AND n.emailed_at IS NULL AND n.read_at IS NULL AND NOT n.is_mandatory_immediate
            SQL, [json_encode($items, JSON_THROW_ON_ERROR)]), worker: true);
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
