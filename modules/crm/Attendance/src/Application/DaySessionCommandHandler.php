<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Attendance\Contracts\AttendanceQueryPort;
use FlexCrm\Modules\Attendance\Domain\ComplianceLnaGuard;
use FlexCrm\Modules\Attendance\Domain\DaySessionStateMachine;
use FlexCrm\Modules\Attendance\Domain\T13TimesheetAggregator;
use FlexCrm\Modules\Attendance\Infrastructure\Eloquent\AttendanceEvents;
use FlexCrm\Modules\Attendance\Infrastructure\Eloquent\AttendanceRepository as Store;
use FlexCrm\Modules\Attendance\Infrastructure\Eloquent\TimesheetRepository;
use FlexCrm\Modules\Tasks\Contracts\WakeupPort;
use FlexCrm\Modules\Tasks\Contracts\WakeupSchedule;
use FlexCrm\Modules\Tasks\Contracts\WakeupTypeRegistry;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final readonly class DaySessionCommandHandler
{
    public function __construct(
        private AttendanceQueryPort $queries,
        private Store $store,
        private DaySessionStateMachine $machine,
        private TimesheetRepository $timesheets,
        private ComplianceLnaGuard $compliance,
        private WakeupPort $wakeups,
        private AttendanceEvents $events,
    ) {}

    public function start(Connection $db, ScopeContext $scope, array $geo, ?string $ip): object
    {
        $company = $scope->scopeId;
        $user = $scope->actorId;
        $now = new DateTimeImmutable('now', new DateTimeZone(T13TimesheetAggregator::TIMEZONE));
        $date = $now->format('Y-m-d');
        $this->timesheets->assertOpen($db, $company, TimesheetRepository::month($date));
        $schedule = $this->queries->schedule($db, $company, $user, $date);
        $settings = Store::table($db, 'tenant_compliance_settings', $company)->lockForUpdate()->first();
        $ack = Store::table($db, 'employee_lna_acks', $company)->where([
            'user_id' => $user, 'lna_policy_version' => $settings?->lna_policy_version,
        ])->lockForUpdate()->first();
        $verdict = $this->compliance->verdict($settings, $ack);
        $id = (string) Str::uuid7();
        $deadline = $now->modify('+16 hours');
        $fields = [
            'id' => $id, 'company_id' => $company, 'user_id' => $user, 'work_date' => $date,
            'schedule_id' => $schedule->id, 'workweek_days' => $schedule->workweek_days,
            'scheduled_minutes' => $schedule->scheduled_minutes, 'sout_hazard_class' => $schedule->sout_hazard_class ?? null,
            'control_mode' => $schedule->control_mode, 'started_at' => $now->format(DATE_ATOM),
            'auto_close_at' => $deadline->format(DATE_ATOM), 'grace_deadline_at' => $deadline->modify('+72 hours')->format(DATE_ATOM),
            'geo_zone_verdict' => $verdict,
        ];
        if ($verdict === 'acknowledged') {
            $fields += $this->geo($db, $company, $id, $geo, $ip, $now);
        }
        $db->table('office_ops.att_day_sessions')->insert($fields);
        $this->schedule($db, $company, $id, WakeupTypeRegistry::AttendanceAutoClose, $deadline);
        if (isset($fields['raw_geo_purge_at'])) {
            $this->schedule($db, $company, $id, WakeupTypeRegistry::PurgeRawGeo, $now->modify('+24 hours'));
        }
        $this->events->emit($db, $scope, 'att.day.started', $id, 'session', $user);

        return $this->store->session($db, $company, $id);
    }

    private function geo(Connection $db, string $company, string $id, array $geo, ?string $ip, DateTimeImmutable $now): array
    {
        $fields = [];
        if ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP)) {
            $fields['checkin_ip_masked'] = $db->scalar(
                'SELECT network(set_masklen(?::inet, ?::integer))::inet::text',
                [$ip, str_contains($ip, ':') ? 48 : 24], false,
            );
        }
        $key = config('attendance.raw_geo_key');
        if (isset($geo['latitude_e7'], $geo['longitude_e7']) && is_string($key)
            && strlen($key = base64_decode($key, true) ?: '') === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            $fields += $this->compliance->encrypt((int) $geo['latitude_e7'], (int) $geo['longitude_e7'], $key, $company, $id);
            $fields['raw_geo_purge_at'] = $now->modify('+24 hours')->format(DATE_ATOM);
        }

        return $fields;
    }

    private function schedule(Connection $db, string $company, string $id, WakeupTypeRegistry $type, DateTimeImmutable $due): void
    {
        $this->wakeups->schedule($db, $company, new WakeupSchedule($type, $type->value.':'.$id, 'att.day_session', $id, $due, (object) []));
    }

    public function mark(Connection $db, ScopeContext $scope, string $id, string $command, ?string $pauseKind = null): object
    {
        $row = $this->store->session($db, $scope->scopeId, $id);
        if ($row->user_id !== $scope->actorId) {
            throw new WireError('att.day.not_found', 404, 'Attendance session was not found.');
        }
        $this->timesheets->assertOpen($db, $row->company_id, TimesheetRepository::month($row->work_date));
        $now = new DateTimeImmutable();
        if ($row->status !== 'open' || $now >= new DateTimeImmutable($row->auto_close_at)) {
            throw new WireError('att.day.invalid_transition', 409, 'The attendance session is closed.');
        }
        if ($command === 'stop') {
            $this->close($db, $scope, $row, $now, 'pending_confirmation', 'stopped');
            $this->wakeups->cancel($db, $row->company_id, WakeupTypeRegistry::AttendanceAutoClose,
                WakeupTypeRegistry::AttendanceAutoClose->value.':'.$id);
        } else {
            $pause = $command === 'pause';
            if ((bool) $row->is_paused === $pause) {
                throw new WireError('att.day.invalid_pause', 409, 'The pause state has already changed.');
            }
            if ($pause) {
                $db->table('office_ops.att_day_pauses')->insert([
                    'company_id' => $row->company_id, 'session_id' => $id, 'pause_kind' => $pauseKind,
                    'started_at' => $now->format(DATE_ATOM),
                ]);
            } else {
                $this->endPause($db, $row, $now);
            }
            Store::table($db, 'day_sessions', $row->company_id)->where('id', $id)->update(['is_paused' => $pause]);
            $this->events->emit($db, $scope, 'att.day.'.($pause ? 'paused' : 'resumed'), $id, 'session', $row->user_id);
        }

        return $this->store->session($db, $row->company_id, $id);
    }

    public function autoClose(Connection $db, ScopeContext $scope, string $id, DateTimeImmutable $now): bool
    {
        $row = $this->store->session($db, $scope->scopeId, $id);
        $deadline = new DateTimeImmutable($row->auto_close_at);
        if ($row->status !== 'open' || $deadline > $now) {
            return false;
        }
        $this->timesheets->assertOpen($db, $row->company_id, TimesheetRepository::month($row->work_date));
        $this->close($db, $scope, $row, $deadline, 'auto_closed', 'auto_closed');

        return true;
    }

    public function decide(Connection $db, ScopeContext $scope, object $row, bool $confirm): object
    {
        $this->timesheets->assertOpen($db, $row->company_id, TimesheetRepository::month($row->work_date));
        $this->transition($db, $scope, $row, $confirm ? 'confirmed' : 'rejected');

        return $this->store->session($db, $row->company_id, $row->id);
    }

    public function correct(Connection $db, ScopeContext $scope, object $row, DateTimeImmutable $stop): void
    {
        $this->transition($db, $scope, $row, 'pending_confirmation', [
            'stopped_at' => $stop->format(DATE_ATOM), 'worked_minutes_total' => $this->worked($db, $row, $stop),
        ], 'stopped');
        $this->transition($db, $scope, $this->store->session($db, $row->company_id, $row->id), 'confirmed');
    }

    private function close(Connection $db, ScopeContext $scope, object $row, DateTimeImmutable $stop, string $target, string $event): void
    {
        $this->endPause($db, $row, $stop);
        $this->transition($db, $scope, $row, $target, [
            'stopped_at' => $stop->format(DATE_ATOM), 'is_paused' => false, 'worked_minutes_total' => $this->worked($db, $row, $stop),
        ], $event);
    }

    private function endPause(Connection $db, object $row, DateTimeImmutable $stop): void
    {
        Store::table($db, 'day_pauses', $row->company_id)->where('session_id', $row->id)
            ->whereNull('ended_at')->update(['ended_at' => $stop->format(DATE_ATOM)]);
    }

    private function worked(Connection $db, object $row, DateTimeImmutable $stop): int
    {
        $seconds = $stop->getTimestamp() - (new DateTimeImmutable($row->started_at))->getTimestamp();
        foreach (Store::table($db, 'day_pauses', $row->company_id)->where([
            'session_id' => $row->id, 'pause_kind' => 'unpaid_meal_108',
        ])->whereNotNull('ended_at')->get() as $pause) {
            $seconds -= max(0, min($stop->getTimestamp(), (new DateTimeImmutable($pause->ended_at))->getTimestamp())
                - (new DateTimeImmutable($pause->started_at))->getTimestamp());
        }

        return intdiv(max(0, $seconds), 60);
    }

    private function transition(Connection $db, ScopeContext $scope, object $row, string $target, array $fields = [], ?string $event = null): void
    {
        if ($target === 'pending_confirmation' && $row->status === $target) {
            Store::table($db, 'day_sessions', $row->company_id)->where('id', $row->id)->update($fields);

            return;
        }
        $count = $this->machine->fire($db, $row, $target, static fn (object $entity, string $status): int =>
            Store::table($db, 'day_sessions', $entity->company_id)->where(['id' => $entity->id, 'status' => $entity->status])
                ->update(['status' => $status] + $fields));
        if ($count !== 1) {
            throw new WireError('att.day.invalid_transition', 409, 'The attendance session changed.');
        }
        $this->events->emit($db, $scope, 'att.day.'.($event ?? $target), $row->id, 'session', $row->user_id);
    }
}
