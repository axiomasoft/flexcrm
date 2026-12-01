<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Calendar\Contracts\CalendarDirectoryStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarQueryPort;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver;
use FlexCrm\Modules\Calendar\Domain\CalendarProblem;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class PgCalendarRepository implements CalendarQueryPort, CalendarDirectoryStore
{
    public function __construct(private CalendarAclResolver $acl) {}

    public function calendars(Connection $db, ScopeContext $scope, int $rank): array
    {
        return $this->visibleCalendars($db, $scope)->orderBy('id')->limit(200)->get()
            ->filter(fn (object $row): bool => $this->rank($row, $scope) >= $rank)->values()->all();
    }

    public function calendar(Connection $db, ScopeContext $scope, string $id, int $rank, bool $lock = false): object
    {
        $row = $this->visibleCalendars($db, $scope)->where('id', $id)
            ->when($lock, static fn (Builder $query) => $query->lockForUpdate())->first();
        if ($row === null || $this->rank($row, $scope) < $rank) {
            throw CalendarProblem::missing();
        }
        $row->access_rank = $this->rank($row, $scope);

        return $row;
    }

    public function busy(Connection $db, ScopeContext $scope, array $calendars, DateTimeImmutable $from,
        DateTimeImmutable $until): array
    {
        if (count($calendars) > 20 || $from >= $until || $until->getTimestamp() - $from->getTimestamp() > 62 * 86400) {
            throw CalendarProblem::invalid();
        }
        $result = [];
        foreach (array_unique($calendars) as $calendar) {
            $this->calendar($db, $scope, $calendar, CalendarAclResolver::BUSY);
            $result[$calendar] = $db->table('office_ops.cal_event_instances')->useWritePdo()->where('calendar_id', $calendar)
                ->where('status', '<>', 'cancelled')->where('transparency', 'opaque')
                ->whereRaw("buffered_slot && pg_catalog.tstzrange(?::timestamptz, ?::timestamptz, '[)')",
                    [$from->format(DATE_ATOM), $until->format(DATE_ATOM)])
                ->selectRaw('buffered_slot AS slot, transparency, status')
                ->get()->all();
        }

        return $result;
    }

    public function save(Connection $db, string $company, string $id, array $fields): void
    {
        $this->saveRecord($db, 'cal_calendars', $company, $id, $fields);
    }

    public function delete(Connection $db, string $company, string $id): void
    {
        $db->table('office_ops.cal_calendars')->where(['company_id' => $company, 'id' => $id])->delete();
    }

    public function share(Connection $db, string $company, string $id, array $share): void
    {
        $db->table('office_ops.cal_calendar_shares')->upsert(
            [['company_id' => $company, 'calendar_id' => $id] + $share],
            ['calendar_id', 'grantee_type', 'grantee_id'], ['access_level'],
        );
    }

    public function resources(Connection $db, array $calendars): array
    {
        return $db->table('office_ops.cal_resources')->useWritePdo()->whereIn('calendar_id', $calendars)
            ->orderBy('id')->limit(200)->get()->all();
    }

    public function resource(Connection $db, string $id): object
    {
        return $db->table('office_ops.cal_resources')->useWritePdo()->where('id', $id)->first()
            ?? throw CalendarProblem::missing();
    }

    public function saveResource(Connection $db, string $company, string $id, array $fields): void
    {
        $this->saveRecord($db, 'cal_resources', $company, $id, $fields);
    }

    public function deleteResource(Connection $db, string $company, string $id): void
    {
        $db->table('office_ops.cal_resources')->where(['company_id' => $company, 'id' => $id])->delete();
    }

    private function saveRecord(Connection $db, string $table, string $company, string $id, array $fields): void
    {
        $table = $db->table('office_ops.'.$table)->useWritePdo();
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
        return $db->table('office_ops.cal_calendars')->useWritePdo()->select('cal_calendars.*')
            ->selectSub($db->table('office_ops.cal_calendar_shares')->selectRaw('max(access_rank)')
                ->whereColumn('calendar_id', 'cal_calendars.id')->where('grantee_type', 'user')
                ->where('grantee_id', $scope->actorId), 'share_rank');
    }

    private function rank(object $row, ScopeContext $scope): int
    {
        return $this->acl->rank($row, $scope->actorId ?? '', $scope->scopeId ?? '', (int) $row->share_rank);
    }
}
