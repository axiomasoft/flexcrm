<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Calendar\Contracts\CalendarDirectoryStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarQuery;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class V2CalendarRepository implements CalendarQuery, CalendarDirectoryStore
{
    public function __construct(
        private CalendarAclResolver $acl,
        private PgCalendarRepository $legacy,
    ) {}

    public function calendars(Connection $db, ScopeContext $scope, int $rank): array
    {
        if (!$this->isV2($db)) {
            return $this->legacy->calendars($db, $scope, $rank);
        }

        return $this->visibleCalendars($db, $scope)->orderBy('id')->limit(200)->get()
            ->filter(fn (object $row): bool => $this->rank($row, $scope) >= $rank)->values()->all();
    }

    public function calendar(Connection $db, ScopeContext $scope, string $id, int $rank, bool $lock = false): object
    {
        if (!$this->isV2($db)) {
            return $this->legacy->calendar($db, $scope, $id, $rank, $lock);
        }

        $row = $this->visibleCalendars($db, $scope)->where('id', $id)
            ->when($lock, static fn (Builder $query) => $query->lockForUpdate())->first();
        if ($row === null || $this->rank($row, $scope) < $rank) {
            throw CalendarProblems::missing();
        }
        $row->access_rank = $this->rank($row, $scope);

        return $row;
    }

    public function busy(Connection $db, ScopeContext $scope, array $calendars, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        if (!$this->isV2($db)) {
            return $this->legacy->busy($db, $scope, $calendars, $from, $until);
        }
        if (count($calendars) > 20 || $from >= $until || $until->getTimestamp() - $from->getTimestamp() > 62 * 86400) {
            throw CalendarProblems::invalid();
        }
        $calendars = array_values(array_unique($calendars));
        if ($calendars === []) {
            return [];
        }
        $rows = $this->visibleCalendars($db, $scope)->whereIn('id', $calendars)->get();
        if ($rows->count() !== count($calendars)) {
            throw CalendarProblems::missing();
        }
        $pairs = [];
        foreach ($rows as $row) {
            if ($this->rank($row, $scope) < CalendarAclResolver::BUSY) {
                throw CalendarProblems::missing();
            }
            $pairs[(string) $row->id] = (string) $row->company_id;
        }
        $result = array_fill_keys($calendars, []);
        $companyIds = [];
        $calendarIds = [];
        foreach ($calendars as $calendar) {
            if (!isset($pairs[$calendar])) {
                throw CalendarProblems::missing();
            }
            $companyIds[] = $pairs[$calendar];
            $calendarIds[] = $calendar;
        }
        $instances = $db->select(<<<'SQL'
            SELECT i.calendar_id, i.buffered_slot AS slot, i.transparency, i.status
              FROM calendar.event_instances AS i
              JOIN ROWS FROM (pg_catalog.unnest(?::uuid[]), pg_catalog.unnest(?::uuid[])) AS p(company_id, calendar_id)
                ON i.company_id = p.company_id AND i.calendar_id = p.calendar_id
             WHERE i.status <> 'cancelled'
               AND i.transparency = 'opaque'
               AND i.buffered_slot && pg_catalog.tstzrange(?::timestamptz, ?::timestamptz, '[)')
            SQL, [
                '{'.implode(',', $companyIds).'}',
                '{'.implode(',', $calendarIds).'}',
                $from->format(DATE_ATOM),
                $until->format(DATE_ATOM),
            ], false);
        foreach ($instances as $instance) {
            $calendar = (string) $instance->calendar_id;
            if (!isset($result[$calendar])) {
                continue;
            }
            unset($instance->calendar_id);
            $result[$calendar][] = $instance;
        }

        return $result;
    }

    public function save(Connection $db, string $company, string $id, array $fields): void
    {
        if (!$this->isV2($db)) {
            $this->legacy->save($db, $company, $id, $fields);

            return;
        }
        $this->saveIntoBuilder($db->table('calendar.calendars')->useWritePdo(), $company, $id, $fields);
    }

    public function delete(Connection $db, string $company, string $id): void
    {
        if (!$this->isV2($db)) {
            $this->legacy->delete($db, $company, $id);

            return;
        }
        $db->table('calendar.calendars')->where(['company_id' => $company, 'id' => $id])->delete();
    }

    public function share(Connection $db, string $company, string $id, array $share): void
    {
        if (!$this->isV2($db)) {
            $this->legacy->share($db, $company, $id, $share);

            return;
        }
        $db->table('calendar.calendar_shares')->upsert(
            [['company_id' => $company, 'calendar_id' => $id] + $share],
            ['calendar_id', 'grantee_type', 'grantee_id'], ['access_level'],
        );
    }

    public function resources(Connection $db, array $calendars): array
    {
        if (!$this->isV2($db)) {
            return $this->legacy->resources($db, $calendars);
        }

        return $db->table('calendar.resources')->useWritePdo()->whereIn('calendar_id', $calendars)
            ->orderBy('id')->limit(200)->get()->all();
    }

    public function resource(Connection $db, string $id): object
    {
        if (!$this->isV2($db)) {
            return $this->legacy->resource($db, $id);
        }

        return $db->table('calendar.resources')->useWritePdo()->where('id', $id)->first()
            ?? throw CalendarProblems::missing();
    }

    public function saveResource(Connection $db, string $company, string $id, array $fields): void
    {
        if (!$this->isV2($db)) {
            $this->legacy->saveResource($db, $company, $id, $fields);

            return;
        }
        $this->saveIntoBuilder($db->table('calendar.resources')->useWritePdo(), $company, $id, $fields);
    }

    public function deleteResource(Connection $db, string $company, string $id): void
    {
        if (!$this->isV2($db)) {
            $this->legacy->deleteResource($db, $company, $id);

            return;
        }
        $db->table('calendar.resources')->where(['company_id' => $company, 'id' => $id])->delete();
    }

    private function isV2(Connection $db): bool
    {
        return (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.calendars') IS NOT NULL", [], false);
    }

    /** @param array<string, mixed> $fields */
    private function saveIntoBuilder(Builder $table, string $company, string $id, array $fields): void
    {
        $identity = ['company_id' => $company, 'id' => $id];
        $row = (clone $table)->where($identity);
        if ($row->exists()) {
            if ($fields !== []) {
                $row->update($fields);
            }
        } else {
            $table->insert($identity + $fields);
        }
    }

    private function visibleCalendars(Connection $db, ScopeContext $scope): Builder
    {
        $shares = $db->table('calendar.calendar_shares as share')
            ->selectRaw('max(share.access_rank)')
            ->whereColumn('share.company_id', 'calendars.company_id')
            ->whereColumn('share.calendar_id', 'calendars.id')
            ->where(['share.grantee_type' => 'user', 'share.grantee_id' => $scope->actorId]);

        return $db->table('calendar.calendars')->useWritePdo()->select('calendars.*')->selectSub($shares, 'share_rank');
    }

    private function rank(object $row, ScopeContext $scope): int
    {
        return $this->acl->rank($row, $scope->actorId ?? '', $scope->scopeId ?? '', (int) $row->share_rank);
    }
}
