<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Analytics;

enum AnalyticsReport: string
{
    case Forecast = 'forecast';
    case Rotten = 'rotten';
    case Funnel = 'funnel';

    /** @return list<string> */
    public function fields(): array
    {
        return match ($this) {
            self::Forecast => ['snapshot_date', 'period_type', 'period_start', 'pipeline_id', 'owner_id', 'forecast_category',
                'base_currency', 'deal_count', 'unweighted_base_minor', 'weighted_base_minor', 'is_final_eod', 'computed_at'],
            self::Rotten => ['deal_id', 'pipeline_id', 'stage_id', 'owner_id', 'owner_department_id', 'rotten_since',
                'severity', 'reason_code', 'overdue_hours', 'snoozed_until', 'detected_at'],
            self::Funnel => ['metric_date', 'pipeline_id', 'flow_mode', 'stage_id', 'entered_count', 'advanced_count',
                'dropped_count', 'median_dwell_sec'],
        };
    }
}
