<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Calendar\Contracts\CalendarSyncStore;
use Illuminate\Database\Connection;

final readonly class V2CalendarSyncRepository implements CalendarSyncStore
{
    public function __construct(
        private PgCalendarSyncRepository $legacy,
        private StateMachineSqlGuard $stateGuard,
    ) {}

    public function connection(Connection $db, string $id, bool $lock = false): object
    {
        return $this->legacy->connection($db, $id, $lock);
    }

    public function connections(Connection $db, array $calendars): array
    {
        return $this->legacy->connections($db, $calendars);
    }

    public function save(Connection $db, string $company, string $id, array $fields): void
    {
        $this->legacy->save($db, $company, $id, $fields);
    }

    public function delete(Connection $db, string $company, string $id): void
    {
        $this->legacy->delete($db, $company, $id);
    }

    public function lockSync(Connection $db, string $id): void
    {
        $this->legacy->lockSync($db, $id);
    }

    public function map(Connection $db, object $connection, string $uid): object
    {
        return $this->legacy->map($db, $connection, $uid);
    }

    public function mapsByHref(Connection $db, string $id): array
    {
        return $this->legacy->mapsByHref($db, $id);
    }

    public function updateMap(Connection $db, string $id, array $fields): void
    {
        $this->legacy->updateMap($db, $id, $fields);
    }

    public function checkpoint(Connection $db, string $id, ?string $cursor): void
    {
        $this->legacy->checkpoint($db, $id, $cursor);
    }

    public function acceptRemote(Connection $db, string $connectionId, string $eventId): void
    {
        $this->legacy->acceptRemote($db, $connectionId, $eventId);
    }

    public function claim(Connection $db, string $id): ?object
    {
        return $this->legacy->claim($db, $id);
    }

    public function finish(Connection $db, object $claim, string $status, ?string $etag, ?string $hash): void
    {
        $this->legacy->finish($db, $claim, $status, $etag, $hash);
    }

    public function fenceExpiredClaims(Connection $db, string $id): bool
    {
        return $this->legacy->fenceExpiredClaims($db, $id);
    }

    public function retryAbsentCreate(Connection $db, object $map): void
    {
        $this->legacy->retryAbsentCreate($db, $map);
    }

    public function uncertain(Connection $db, object $map): ?object
    {
        return $this->legacy->uncertain($db, $map);
    }

    public function recover(Connection $db, object $claim, bool $matched, bool $localDiffers): void
    {
        $this->legacy->recover($db, $claim, $matched, $localDiffers);
    }

    public function rotation(Connection $db, string $company, string $id, DateTimeImmutable $now): ?object
    {
        return $this->legacy->rotation($db, $company, $id, $now);
    }

    public function stage(Connection $db, object $event, string $ical, ?string $connectionId = null): void
    {
        if (!(bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.sync_outbound_intents') IS NOT NULL", [], false)) {
            $this->legacy->stage($db, $event, $ical, $connectionId);

            return;
        }

        $this->stateGuard->runGuarded(
            'calendar.sync_outbound_intent',
            ['calendar.sync_outbound_intents'],
            static fn () => $db->statement(<<<'SQL'
                INSERT INTO calendar.sync_outbound_intents
                    (company_id, connection_id, cal_event_id, ical_data)
                SELECT company_id, id, ?, ? FROM calendar.sync_connections
                WHERE company_id = ? AND calendar_id = ? AND provider = 'caldav'
                    AND (?::uuid IS NULL OR id = ?::uuid)
                ON CONFLICT (connection_id, cal_event_id) DO UPDATE SET
                    ical_data = EXCLUDED.ical_data, revision = sync_outbound_intents.revision + 1,
                    status = CASE WHEN sync_outbound_intents.status IN ('in_flight', 'reconcile', 'rebase')
                             THEN sync_outbound_intents.status ELSE 'pending' END,
                    operation_id = CASE WHEN sync_outbound_intents.status IN ('in_flight', 'reconcile', 'rebase')
                                   THEN sync_outbound_intents.operation_id ELSE pg_catalog.uuidv7() END
                SQL, [$event->id, $ical, $event->company_id, $event->calendar_id, $connectionId, $connectionId]),
            $db,
        );
    }
}
