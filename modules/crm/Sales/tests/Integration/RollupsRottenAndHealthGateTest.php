<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use DateTimeImmutable;
use FlexCrm\Modules\Sales\Domain\Health\HealthScores;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgAccountHealthRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgCrmAnalyticsRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgCrmWakeupRepository;
use FlexCrm\Modules\Organization\Contracts\SignedSnapshotVerifierInterface;
use Illuminate\Database\PostgresConnection;
use stdClass;

require_once __DIR__.'/CrmTimelinePostgresTestCase.php';

final class RollupsRottenAndHealthGateTest extends CrmTimelinePostgresTestCase
{
    public function testOverridesRejectAnExpiryBeyondNinetyDaysAndRecomputeOnExpiry(): void
    {
        $this->transaction(function (PostgresConnection $db): void {
            $pdo = $db->getPdo();
            $id = self::sql($pdo, <<<'SQL'
                INSERT INTO crm.crm_companies (company_id, entity_kind, name, normalized_name)
                VALUES (?, 'other', 'Example', 'example') RETURNING id
                SQL, [$this->companyA])->fetchColumn();
            $this->expectSqlState($pdo, '23514', fn () => self::sql($pdo, <<<'SQL'
                INSERT INTO crm.crm_health_overrides (company_id, crm_company_id, override_score, reason, author_id, expires_at)
                VALUES (?, ?, 80, 'Manual review', ?, clock_timestamp() + interval '91 days')
                SQL, [$this->companyA, $id, $this->actor]));

            $verifier = $this->createStub(SignedSnapshotVerifierInterface::class);
            $verifier->method('verify')->willReturn(new stdClass());
            $repo = new PgAccountHealthRepository($verifier);
            $repo->refresh($db, $this->companyA, $id, new HealthScores(80, 80, 80, 80));
            $overrideId = $repo->createOverride($db, $this->companyA, $id, $this->actor, 40, 'at_risk', 'Escalation', new DateTimeImmutable('+7 days'));
            self::assertSame(40, (int) $repo->find($db, $this->companyA, $id)['effective_score']);

            $db->update('UPDATE crm.crm_health_overrides SET expires_at = clock_timestamp() - interval \'1 minute\' WHERE company_id = ? AND id = ?', [$this->companyA, $overrideId]);
            $repo->expireOverrides($db, $this->companyA, $id);
            $after = $repo->find($db, $this->companyA, $id);
            self::assertNull($after['active_override_id']);
            self::assertSame(80, (int) $after['effective_score']);
            self::assertSame('healthy', $after['effective_band']);
        });
    }

    public function testPendingApprovalPausesAndCombinedModeMatchesValidRottenAnchors(): void
    {
        $this->transaction(function (PostgresConnection $db): void {
            $pdo = $db->getPdo();
            [$pipeline, $stage, $pending] = $this->pipeline($pdo, SalesEntity::Deal);
            $db->update("UPDATE crm.crm_stages SET rotten_enabled = true, rotten_mode = 'combined' WHERE company_id = ? AND id = ?", [$this->companyA, $stage]);
            $deal = self::sql($pdo, <<<'SQL'
                INSERT INTO crm.crm_deals (company_id, pipeline_id, stage_id, pending_gate_stage_id, title, owner_id, base_currency, amount_base_minor, expected_close_date)
                VALUES (?, ?, ?, ?, 'Blocked deal', ?, 'USD', 5000, '2026-05-15') RETURNING id
                SQL, [$this->companyA, $pipeline, $stage, $pending, $this->actor])->fetchColumn();
            $db->insert(<<<'SQL'
                INSERT INTO crm.crm_rotten_queue (company_id, deal_id, pipeline_id, stage_id, owner_id,
                    rotten_since, severity, reason_code, overdue_hours, detected_at)
                VALUES (?, ?, ?, ?, ?, clock_timestamp(), 'warning', 'business_hours_elapsed', 1, clock_timestamp())
                SQL, [$this->companyA, $deal, $pipeline, $stage, $this->actor]);
            $wakeups = new PgCrmWakeupRepository();
            $wakeups->checkRotten($db, $this->companyA, $deal, new DateTimeImmutable('-1 day'), null, null);
            self::assertSame(0, (int) $db->scalar('SELECT count(*) FROM crm.crm_rotten_queue WHERE deal_id = ?', [$deal], false));

            $db->update('UPDATE crm.crm_deals SET pending_gate_stage_id = NULL WHERE company_id = ? AND id = ?', [$this->companyA, $deal]);
            $entered = (string) $db->scalar('SELECT stage_entered_at FROM crm.crm_deals WHERE company_id = ? AND id = ?', [$this->companyA, $deal], false);
            $wakeups->checkRotten($db, $this->companyA, $deal, new DateTimeImmutable('-2 hours'), $entered, $stage);
            self::assertSame(1, (int) $db->scalar('SELECT count(*) FROM crm.crm_rotten_queue WHERE deal_id = ?', [$deal], false));

            $analytics = new PgCrmAnalyticsRepository();
            $today = new DateTimeImmutable('today 23:55:00+00:00');
            $analytics->refreshDaily($db, $this->companyA, $today);
            $analytics->closeForecast($db, $this->companyA, $today);
            self::assertSame(2, (int) $db->scalar('SELECT count(*) FROM crm.crm_forecast_rollup WHERE company_id = ? AND is_final_eod', [$this->companyA], false));
        });
    }
}
