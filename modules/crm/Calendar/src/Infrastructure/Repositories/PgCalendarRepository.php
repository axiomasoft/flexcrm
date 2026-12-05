<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Calendar\Contracts\CalendarDirectoryStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarQuery;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class PgCalendarRepository implements CalendarQuery, CalendarDirectoryStore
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
            throw CalendarProblems::missing();
        }
        $row->access_rank = $this->rank($row, $scope);

        return $row;
    }

    public function busy(Connection $db, ScopeContext $scope, array $calendars, DateTimeImmutable $from,
        DateTimeImmutable $until): array
    {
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
            // Shared calendars keep the owning company, not the caller's active company.
            $pairs[(string) $row->id] = (string) $row->company_id;
        }
        $result = array_fill_keys($calendars, []);
        $placeholders = implode(', ', array_fill(0, count($pairs), '(?::uuid, ?::uuid)'));
        $bindings = [];
        foreach ($calendars as $calendar) {
            if (!isset($pairs[$calendar])) {
                throw CalendarProblems::missing();
            }
            $bindings[] = $pairs[$calendar];
            $bindings[] = $calendar;
        }
        $bindings[] = $from->format(DATE_ATOM);
        $bindings[] = $until->format(DATE_ATOM);
        $instances = $db->select(<<<SQL
            SELECT calendar_id, buffered_slot AS slot, transparency, status
              FROM office_ops.cal_event_instances
             WHERE (company_id, calendar_id) IN ($placeholders)
               AND status <> 'cancelled'
               AND transparency = 'opaque'
               AND buffered_slot && pg_catalog.tstzrange(?::timestamptz, ?::timestamptz, '[)')
            SQL, $bindings, false);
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
            ?? throw CalendarProblems::missing();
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
        $departments = $db->table('org.org_department_members as member')
            ->join('org.org_departments as department', static fn ($join) => $join
                ->on('department.company_id', 'member.company_id')->on('department.id', 'member.department_id'))
            ->whereColumn('member.company_id', 'share.company_id')->whereColumn('member.department_id', 'share.grantee_id')
            ->where('member.user_id', $scope->actorId)->whereNull('department.deleted_at');
        $groups = $db->table('access.acc_node_ancestors as membership')
            ->whereColumn('membership.company_id', 'share.company_id')->whereColumn('membership.ancestor_id', 'share.grantee_id')
            ->where(['membership.resource_type' => 'group_membership', 'membership.descendant_id' => $scope->actorId,
                'membership.depth' => 1]);
        $shares = $db->table('office_ops.cal_calendar_shares as share')->selectRaw('max(share.access_rank)')
            ->whereColumn('share.company_id', 'cal_calendars.company_id')->whereColumn('share.calendar_id', 'cal_calendars.id')
            ->where(static fn (Builder $query) => $query
                ->where(['share.grantee_type' => 'user', 'share.grantee_id' => $scope->actorId])
                ->orWhere(static fn (Builder $department) => $department->where('share.grantee_type', 'department')->whereExists($departments))
                ->orWhere(static fn (Builder $group) => $group->where('share.grantee_type', 'group')->whereExists($groups)));

        return $db->table('office_ops.cal_calendars')->useWritePdo()->select('cal_calendars.*')->selectSub($shares, 'share_rank');
    }

    private function rank(object $row, ScopeContext $scope): int
    {
        return $this->acl->rank($row, $scope->actorId ?? '', $scope->scopeId ?? '', (int) $row->share_rank);
    }
}
