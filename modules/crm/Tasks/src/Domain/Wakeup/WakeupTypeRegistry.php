<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Wakeup;

enum WakeupTypeRegistry: string
{
    case RottenCheck = 'crm.rotten_check';
    case RequestSla = 'crm.request_sla';
    case TimelinePartitionEnsure = 'crm.timeline_partition_ensure';
    case RelationsIntegritySweep = 'crm.relations_integrity_sweep';
    case AnalyticsRollup = 'crm.analytics_rollup';
    case ForecastEod = 'crm.forecast_eod';
    case QuotaReconcile = 'crm.quota_reconcile';
    case HealthOverrideExpire = 'crm.health_override_expire';
    case AccountHealthRecalc = 'crm.account_health_recalc';
    case RecurrenceMaterialize = 'tsk.recurrence_materialize';
    case DueReminder = 'tsk.due_reminder';
    case OverdueCheck = 'tsk.overdue_check';
    case OverdueEscalation = 'tsk.overdue_escalation';
    case TimerAutocap = 'tsk.timer_autocap';
    case KpiReconcile = 'tsk.kpi_reconcile';
    case StepResume = 'wfl.step_resume';
    case TimerFire = 'wfl.timer_fire';
    case ApprovalSla = 'wfl.approval_sla';
    case ApprovalEscalate = 'wfl.approval_escalate';
    case IncidentRetry = 'wfl.incident_retry';
    case DeactivatedReroute = 'wfl.deactivated_reroute';
    case IndexBackfill = 'proc.idx_backfill';
    case IndexDrop = 'proc.idx_drop';
    case AckReminder = 'soc.ack_reminder';
    case CalendarReminder = 'cal.reminder.fire';
    case CalendarHorizon = 'cal.horizon.extend';
    case CalendarResourceHold = 'cal.resource_booking.expire_hold';
    case CalendarBookingHold = 'cal.booking_hold.expire';
    case CalendarSyncPull = 'cal.sync.pull';
    case CalendarSyncPush = 'cal.sync.push';
    case CalendarSecretRotationAudit = 'cal.sync.secret_rotation_audit';
    case AttendanceAutoClose = 'att.day.auto_close';
    case AttendancePlannedStop = 'att.day.planned_stop';
    case TimesheetRecalc = 'att.timesheet.nightly_recalc';
    case TimesheetReminder = 'att.timesheet.reminder';
    case PurgeRawGeo = 'att.compliance.purge_raw_geo';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
