<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg;

use Closure;
use FlexCrm\Modules\Attendance\Domain\Contracts\WorkScheduleRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\WorkSchedule;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * PostgreSQL 19 repository for `attendance.work_schedules`.
 */
final readonly class PgWorkScheduleRepository implements WorkScheduleRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function listByCompany(string $companyId): array
    {
        $rows = $this->conn()->select(
            'SELECT * FROM attendance.work_schedules WHERE company_id = ?::uuid ORDER BY title ASC, id ASC',
            [$companyId],
        );

        return array_map(self::hydrate(...), $rows);
    }

    public function findById(string $companyId, string $scheduleId): ?WorkSchedule
    {
        $row = $this->conn()->selectOne(
            'SELECT * FROM attendance.work_schedules WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1',
            [$companyId, $scheduleId],
        );

        return $row !== null ? self::hydrate($row) : null;
    }

    private static function hydrate(mixed $row): WorkSchedule
    {
        $d = $row instanceof stdClass ? (array) $row : (array) $row;
        /** @var array<string, mixed> $pattern */
        $pattern = is_string($d['pattern_json'] ?? null)
            ? (json_decode($d['pattern_json'], true) ?: [])
            : (is_array($d['pattern_json'] ?? null) ? $d['pattern_json'] : []);

        return new WorkSchedule(
            id: (string) ($d['id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            workCalendarId: (string) ($d['work_calendar_id'] ?? ''),
            title: (string) ($d['title'] ?? ''),
            weeklyMinutes: WorkMinutes::fromInt((int) ($d['weekly_minutes'] ?? 2400)),
            pattern: $pattern,
            dailyDefaultMinutes: (int) ($pattern['daily_default_minutes'] ?? 480),
        );
    }

    private function conn(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
