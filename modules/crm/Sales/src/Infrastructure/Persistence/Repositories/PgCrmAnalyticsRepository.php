<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Sales\Domain\Analytics\AnalyticsReport;
use FlexCrm\Modules\Sales\Application\Analytics\Ports\AnalyticsRepository;
use Illuminate\Database\ConnectionInterface;

final class PgCrmAnalyticsRepository implements AnalyticsRepository
{
    public function read(ConnectionInterface $db, string $company, AnalyticsReport $report, ?string $date): array
    {
        [$table, $filter, $sort] = match ($report) {
            AnalyticsReport::Forecast => ['crm_forecast_rollup', 'snapshot_date = COALESCE(CAST(? AS date), CURRENT_DATE)', 'period_start, period_type, pipeline_id, owner_id, forecast_category'],
            AnalyticsReport::Rotten => ['crm_rotten_queue', 'true', 'rotten_since, deal_id'],
            AnalyticsReport::Funnel => ['crm_conversion_funnel_daily', 'metric_date = COALESCE(CAST(? AS date), CURRENT_DATE)', 'pipeline_id, flow_mode, stage_id'],
        };
        $columns = implode(', ', $report->fields());
        $bindings = $report === AnalyticsReport::Rotten ? [$company] : [$company, $date];
        $rows = $db->select("SELECT $columns FROM crm.$table WHERE company_id = ? AND $filter ORDER BY $sort LIMIT 200", $bindings, false);

        return array_map(static fn (object $row): array => (array) $row, $rows);
    }

    public function refreshDaily(ConnectionInterface $db, string $company, DateTimeImmutable $day): void
    {
        $date = $day->format('Y-m-d');
        $zone = $day->getTimezone()->getName();
        $bindings = [$company, $date, $zone];
        foreach (['crm_deal_metrics_daily', 'crm_owner_pipeline_daily', 'crm_conversion_funnel_daily'] as $table) {
            $db->delete("DELETE FROM crm.$table WHERE company_id = ? AND metric_date = ?", [$company, $date]);
        }
        $this->refreshDealMetrics($db, $bindings);
        $this->refreshOwnerPipeline($db, $bindings);
        $this->refreshFunnel($db, $bindings);
    }

    /** @param list<string> $bindings */
    private function refreshDealMetrics(ConnectionInterface $db, array $bindings): void
    {
        $db->statement(<<<'SQL'
            WITH args AS (
                SELECT CAST(? AS uuid) AS company_id, CAST(? AS date) AS day, CAST(? AS text) AS tz
            ), bounds AS (
                SELECT *, day::timestamp AT TIME ZONE tz AS starts, (day + 1)::timestamp AT TIME ZONE tz AS ends FROM args
            ), classified AS (
                SELECT d.*, w.day, d.created_at >= w.starts AND d.created_at < w.ends AS created,
                    d.closed_at >= w.starts AND d.closed_at < w.ends AS closed
                FROM bounds w JOIN crm.crm_deals d ON d.company_id = w.company_id
                WHERE d.archived_at IS NULL AND (d.created_at >= w.starts AND d.created_at < w.ends
                    OR d.closed_at >= w.starts AND d.closed_at < w.ends)
            )
            INSERT INTO crm.crm_deal_metrics_daily (
                company_id, metric_date, pipeline_id, source_id, base_currency, deals_created, deals_won, deals_lost,
                won_amount_base_minor, lost_amount_base_minor, avg_cycle_seconds
            )
            SELECT company_id, day, pipeline_id, coalesce(source_id, '00000000-0000-0000-0000-000000000000'), min(base_currency),
                count(*) FILTER (WHERE created), count(*) FILTER (WHERE closed AND status = 'won'),
                count(*) FILTER (WHERE closed AND status = 'lost'),
                coalesce(sum(amount_base_minor) FILTER (WHERE closed AND status = 'won'), 0),
                coalesce(sum(amount_base_minor) FILTER (WHERE closed AND status = 'lost'), 0),
                avg(extract(epoch FROM closed_at - created_at)) FILTER (WHERE closed AND status IN ('won','lost'))
            FROM classified GROUP BY 1, 2, 3, 4
            HAVING count(DISTINCT base_currency) = 1
            SQL, $bindings);
    }

    /** @param list<string> $bindings */
    private function refreshOwnerPipeline(ConnectionInterface $db, array $bindings): void
    {
        $db->statement(<<<'SQL'
            WITH args AS (SELECT CAST(? AS uuid) AS company_id, CAST(? AS date) AS day, CAST(? AS text) AS tz),
            cutoff AS (SELECT *, LEAST(pg_catalog.statement_timestamp(), (day + 1)::timestamp AT TIME ZONE tz) AS at FROM args)
            INSERT INTO crm.crm_owner_pipeline_daily (
                company_id, metric_date, pipeline_id, stage_id, owner_id, base_currency, open_count,
                open_amount_base_minor, weighted_amount_base_minor, avg_dwell_seconds
            )
            SELECT d.company_id, c.day, d.pipeline_id, d.stage_id, d.owner_id, min(d.base_currency), count(*),
                sum(d.amount_base_minor), round(sum(d.amount_base_minor::numeric * d.win_probability) / 100),
                avg(extract(epoch FROM c.at - d.stage_entered_at))
            FROM cutoff c JOIN crm.crm_deals d ON d.company_id = c.company_id
            WHERE d.status = 'open' AND d.archived_at IS NULL AND d.stage_entered_at < c.at
            GROUP BY 1, 2, 3, 4, 5 HAVING count(DISTINCT d.base_currency) = 1
            SQL, $bindings);
    }

    /** @param list<string> $bindings */
    private function refreshFunnel(ConnectionInterface $db, array $bindings): void
    {
        $db->statement(<<<'SQL'
            WITH args AS (SELECT CAST(? AS uuid) AS company_id, CAST(? AS date) AS day, CAST(? AS text) AS tz),
            cutoff AS (SELECT *, day::timestamp AT TIME ZONE tz AS starts, (day + 1)::timestamp AT TIME ZONE tz AS ends FROM args),
            visits AS (
                SELECT h.*, c.day, h.entered_at >= c.starts AND h.entered_at < c.ends AS entered,
                    h.exited_at >= c.starts AND h.exited_at < c.ends AS exited,
                    CASE WHEN h.entity_type = 'lead' OR d.source_lead_id IS NOT NULL OR r.converted_lead_id IS NOT NULL
                        THEN 'via_lead' ELSE 'direct' END AS flow,
                    nxt.transition_kind AS next_transition
                FROM cutoff c JOIN crm.crm_stage_history h ON h.company_id = c.company_id
                LEFT JOIN crm.crm_deals d ON h.entity_type = 'deal' AND d.company_id = h.company_id AND d.id = h.entity_id
                LEFT JOIN crm.crm_requests r ON h.entity_type = 'request' AND r.company_id = h.company_id AND r.id = h.entity_id
                LEFT JOIN crm.crm_stage_history nxt ON nxt.company_id = h.company_id AND nxt.entity_type = h.entity_type
                    AND nxt.entity_id = h.entity_id AND nxt.visit_seq = h.visit_seq + 1
                WHERE (h.entered_at >= c.starts AND h.entered_at < c.ends OR h.exited_at >= c.starts AND h.exited_at < c.ends)
                    AND h.to_pipeline_id IS NOT NULL AND h.to_stage_id IS NOT NULL
            )
            INSERT INTO crm.crm_conversion_funnel_daily (
                company_id, metric_date, pipeline_id, flow_mode, stage_id, entered_count, advanced_count, dropped_count, median_dwell_sec
            )
            SELECT company_id, day, to_pipeline_id, flow, to_stage_id,
                count(*) FILTER (WHERE entered),
                count(*) FILTER (WHERE exited AND next_transition IN ('stage_move','pipeline_transfer','close_won','convert')),
                count(*) FILTER (WHERE exited AND next_transition = 'close_lost'),
                percentile_disc(0.5) WITHIN GROUP (ORDER BY dwell_time_seconds)
                    FILTER (WHERE exited AND dwell_time_seconds IS NOT NULL)
            FROM visits GROUP BY 1,2,3,4,5
            SQL, $bindings);
    }

    public function closeForecast(ConnectionInterface $db, string $company, DateTimeImmutable $day): void
    {
        $late = $day->setTime(23, 55);
        $existing = $db->selectOne(<<<'SQL'
            SELECT 1 FROM crm.crm_forecast_rollup WHERE company_id = ? AND snapshot_date = ? AND is_final_eod LIMIT 1
            SQL, [$company, $late->format('Y-m-d')], false);
        if ($existing !== null) {
            return;
        }

        $db->statement(<<<'SQL'
            WITH args AS (SELECT CAST(? AS uuid) AS company_id, CAST(? AS date) AS snapshot_date)
            INSERT INTO crm.crm_forecast_rollup (
                company_id, snapshot_date, period_type, period_start, pipeline_id, owner_id, forecast_category,
                base_currency, deal_count, unweighted_base_minor, weighted_base_minor, is_final_eod, computed_at
            )
            SELECT d.company_id, a.snapshot_date, p.period, date_trunc(p.period, d.expected_close_date::timestamp)::date,
                d.pipeline_id, d.owner_id, d.forecast_category, min(d.base_currency), count(*), sum(d.amount_base_minor),
                round(sum(d.amount_base_minor::numeric * d.win_probability) / 100), true, pg_catalog.statement_timestamp()
            FROM args a JOIN crm.crm_deals d ON d.company_id = a.company_id
            CROSS JOIN (VALUES ('month'), ('quarter')) AS p(period)
            WHERE d.status IN ('open','won') AND d.archived_at IS NULL AND d.expected_close_date IS NOT NULL
                AND d.forecast_category <> 'omitted'
            GROUP BY 1,2,3,4,5,6,7 HAVING count(DISTINCT d.base_currency) = 1
            ON CONFLICT (company_id, snapshot_date, period_type, period_start, pipeline_id, owner_id, forecast_category)
            DO UPDATE SET base_currency = EXCLUDED.base_currency, deal_count = EXCLUDED.deal_count,
                unweighted_base_minor = EXCLUDED.unweighted_base_minor, weighted_base_minor = EXCLUDED.weighted_base_minor,
                is_final_eod = true, computed_at = EXCLUDED.computed_at
            WHERE NOT crm_forecast_rollup.is_final_eod
            SQL, [$company, $late->format('Y-m-d')]);
    }
}
