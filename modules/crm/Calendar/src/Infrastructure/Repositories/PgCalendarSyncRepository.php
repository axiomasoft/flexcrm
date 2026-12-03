<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Contracts\CalendarSyncStore;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Infrastructure\SodiumSyncSecretCipher;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final class PgCalendarSyncRepository implements CalendarSyncStore
{
    public function connection(Connection $db, string $id, bool $lock = false): object
    {
        return $this->connectionsQuery($db)->where('id', $id)->when($lock, static fn (Builder $query) => $query->lockForUpdate())
            ->selectRaw("*, encode(secret_nonce, 'hex') AS nonce_hex, encode(secret_ciphertext, 'hex') AS ciphertext_hex")
            ->first() ?? throw CalendarProblems::missing();
    }

    public function connections(Connection $db, array $calendars): array
    {
        return $this->connectionsQuery($db)->whereIn('calendar_id', $calendars)->orderBy('id')->limit(200)
            ->get(['id', 'calendar_id', 'provider', 'endpoint', 'secret_rotated_at', 'rotation_status'])->all();
    }

    public function save(Connection $db, string $company, string $id, array $fields): void
    {
        $key = ['id' => $id, 'company_id' => $company];
        $records = $this->connectionsQuery($db);
        if (isset($fields['nonce_hex'], $fields['ciphertext_hex'])) {
            $fields['secret_nonce'] = '\\x'.$fields['nonce_hex'];
            $fields['secret_ciphertext'] = '\\x'.$fields['ciphertext_hex'];
            unset($fields['nonce_hex'], $fields['ciphertext_hex']);
        }
        if ((clone $records)->where($key)->exists()) {
            $records->where($key)->update($fields + ['sync_revision' => $db->raw('sync_revision + 1')]);
        } else {
            $records->insert($key + $fields);
        }
    }

    public function delete(Connection $db, string $company, string $id): void
    {
        if ($db->table('office_ops.cal_sync_outbound_intents')->useWritePdo()->where('connection_id', $id)
            ->whereIn('status', ['in_flight', 'reconcile', 'rebase'])->exists()) {
            throw CalendarProblems::contention();
        }
        $this->connectionsQuery($db)->where(['company_id' => $company, 'id' => $id])->delete();
    }

    public function lockSync(Connection $db, string $id): void
    {
        $key = unpack('N', hash('sha256', strtolower($id), true))[1];
        if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(9020, ?::integer)',
            [$key > 2147483647 ? $key - 4294967296 : $key], false) !== true) {
            throw CalendarProblems::contention();
        }
    }

    public function map(Connection $db, object $connection, string $uid): object
    {
        return $db->selectOne(<<<'SQL'
            INSERT INTO office_ops.cal_sync_event_map (company_id, connection_id, external_uid)
            VALUES (?, ?, ?)
            ON CONFLICT (connection_id, external_uid) DO SELECT FOR UPDATE
            RETURNING id, connection_id, cal_event_id, external_uid, external_href, external_etag, last_pushed_etag, last_synced_hash, raw_ical
            SQL, [$connection->company_id, $connection->id, $uid], useReadPdo: false);
    }

    public function mapsByHref(Connection $db, string $id): array
    {
        return $db->table('office_ops.cal_sync_event_map')->useWritePdo()->where('connection_id', $id)
            ->whereNotNull('external_href')->get()->keyBy('external_href')->all();
    }

    public function updateMap(Connection $db, string $id, array $fields): void
    {
        $db->table('office_ops.cal_sync_event_map')->where('id', $id)->update($fields);
    }

    public function checkpoint(Connection $db, string $id, ?string $cursor): void
    {
        $this->connectionsQuery($db)->where('id', $id)->update([
            'sync_cursor' => $cursor, 'sync_revision' => $db->raw('sync_revision + 1'),
        ]);
    }

    public function stage(Connection $db, object $event, string $ical, ?string $connectionId = null): void
    {
        $db->statement(<<<'SQL'
            INSERT INTO office_ops.cal_sync_outbound_intents
                (company_id, connection_id, cal_event_id, ical_data)
            SELECT company_id, id, ?, ? FROM office_ops.cal_sync_connections
            WHERE company_id = ? AND calendar_id = ? AND provider = 'caldav'
                AND (?::uuid IS NULL OR id = ?::uuid)
            ON CONFLICT (connection_id, cal_event_id) DO UPDATE SET
                ical_data = EXCLUDED.ical_data, revision = cal_sync_outbound_intents.revision + 1,
                status = CASE WHEN cal_sync_outbound_intents.status IN ('in_flight', 'reconcile', 'rebase')
                         THEN cal_sync_outbound_intents.status ELSE 'pending' END,
                operation_id = CASE WHEN cal_sync_outbound_intents.status IN ('in_flight', 'reconcile', 'rebase')
                               THEN cal_sync_outbound_intents.operation_id ELSE pg_catalog.uuidv7() END
            SQL, [$event->id, $ical, $event->company_id, $event->calendar_id, $connectionId, $connectionId]);
    }

    public function acceptRemote(Connection $db, string $connectionId, string $eventId): void
    {
        $intent = $db->table('office_ops.cal_sync_outbound_intents')->useWritePdo()
            ->where(['connection_id' => $connectionId, 'cal_event_id' => $eventId]);
        $current = (clone $intent)->lock('FOR UPDATE NOWAIT')->first(['status']);
        if ($current?->status === 'in_flight') {
            throw CalendarProblems::contention();
        }
        $intent->whereIn('status', ['pending', 'reconcile', 'rebase'])->update(['status' => 'superseded']);
    }

    public function claim(Connection $db, string $id): ?object
    {
        $intent = $db->table('office_ops.cal_sync_outbound_intents')->useWritePdo()
            ->where(['connection_id' => $id, 'status' => 'pending'])->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();
        if ($intent === null) {
            return null;
        }
        $map = $db->table('office_ops.cal_sync_event_map')->useWritePdo()
            ->where(['connection_id' => $id, 'cal_event_id' => $intent->cal_event_id])->first();
        $intent->href = $map->external_href ?? null;
        $intent->etag = $map->external_etag ?? null;
        $db->table('office_ops.cal_sync_outbound_intents')->where('id', $intent->id)->update([
            'status' => 'in_flight', 'claimed_at' => $db->raw('pg_catalog.clock_timestamp()'),
            'sent_revision' => $intent->revision, 'sent_ical' => $intent->ical_data,
        ]);

        return $intent;
    }

    public function finish(Connection $db, object $claim, string $status, ?string $etag, ?string $hash): void
    {
        $table = $db->table('office_ops.cal_sync_outbound_intents')->useWritePdo();
        $intent = (clone $table)->where(['id' => $claim->id, 'operation_id' => $claim->operation_id, 'status' => 'in_flight'])
            ->lockForUpdate()->first();
        if ($intent === null) {
            return;
        }
        if ($status === 'pushed') {
            $db->table('office_ops.cal_sync_event_map')->where(['connection_id' => $claim->connection_id, 'cal_event_id' => $claim->cal_event_id])
                ->update(['last_pushed_etag' => $etag, 'external_etag' => $etag, 'last_synced_hash' => $hash, 'raw_ical' => $claim->ical_data]);
        }
        $changed = $intent->revision !== $claim->revision && $status === 'pushed';
        $table->where('id', $claim->id)->update([
            'status' => $changed ? 'pending' : $status,
            'operation_id' => $changed ? $db->raw('pg_catalog.uuidv7()') : $claim->operation_id,
        ]);
    }

    public function fenceExpiredClaims(Connection $db, string $id): bool
    {
        $table = $db->table('office_ops.cal_sync_outbound_intents')->useWritePdo()->where('connection_id', $id);
        (clone $table)->where('status', 'in_flight')->whereRaw("claimed_at < pg_catalog.clock_timestamp() - interval '5 minutes'")
            ->update(['status' => 'reconcile']);

        return $table->whereIn('status', ['reconcile', 'rebase'])->exists();
    }

    public function retryAbsentCreate(Connection $db, object $map): void
    {
        $db->table('office_ops.cal_sync_outbound_intents')->where([
            'connection_id' => $map->connection_id, 'cal_event_id' => $map->cal_event_id,
        ])->whereIn('status', ['reconcile', 'rebase'])->update([
            'status' => 'pending', 'operation_id' => $db->raw('pg_catalog.uuidv7()'),
        ]);
    }

    public function uncertain(Connection $db, object $map): ?object
    {
        if ($map->cal_event_id === null) {
            return null;
        }

        return $db->table('office_ops.cal_sync_outbound_intents')->useWritePdo()
            ->where(['connection_id' => $map->connection_id, 'cal_event_id' => $map->cal_event_id])
            ->whereIn('status', ['reconcile', 'rebase'])->lockForUpdate()->first();
    }

    public function recover(Connection $db, object $claim, bool $matched, bool $localDiffers): void
    {
        if (!$matched && $claim->status !== 'rebase') {
            return;
        }
        $pending = $localDiffers && (!$matched || $claim->revision !== $claim->sent_revision);
        $db->table('office_ops.cal_sync_outbound_intents')
            ->where(['id' => $claim->id, 'operation_id' => $claim->operation_id, 'status' => $claim->status])
            ->update(['status' => $pending ? 'pending' : 'pushed',
                'operation_id' => $pending ? $db->raw('pg_catalog.uuidv7()') : $claim->operation_id]);
    }

    public function rotation(Connection $db, string $company, string $id, DateTimeImmutable $now): ?object
    {
        $records = $this->connectionsQuery($db)->where(['company_id' => $company, 'id' => $id]);
        $row = $records->lockForUpdate()->first(['id', 'rotation_status', 'secret_rotated_at']);
        if ($row !== null) {
            $status = SodiumSyncSecretCipher::rotationStatus(new DateTimeImmutable($row->secret_rotated_at), $now);
            $row->next_status = $status;
            if ($row->rotation_status !== $status) {
                $records->update(['rotation_status' => $status]);
            }
        }

        return $row;
    }

    private function connectionsQuery(Connection $db): Builder
    {
        return $db->table('office_ops.cal_sync_connections')->useWritePdo();
    }
}
