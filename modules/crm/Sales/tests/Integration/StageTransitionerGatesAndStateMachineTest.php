<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

require_once __DIR__.'/CrmSalesPostgresTestCase.php';

final class StageTransitionerGatesAndStateMachineTest extends CrmSalesPostgresTestCase
{
    public function testRawStatusUpdatesRequireStateMachineInPhpAndPostgres(): void
    {
        $pdo = self::runtime();
        [$db, , , $stages] = $this->sales($pdo);
        $db->beginTransaction();
        try {
            $this->scope($pdo, $this->companyA);
            [$pipeline] = $this->pipeline($pdo, SalesEntity::Deal);
            $deal = $stages->initialize(SalesEntity::Deal, $pipeline, ['title' => 'Deal', 'owner_id' => $this->actor]);
            $sql = "UPDATE crm.crm_deals SET status = 'won', fx_snapshot_locked = true WHERE id = ?";
            $this->expectSqlState($pdo, '42501', fn () => self::sql($pdo, $sql, [$deal['id']]));
            (new StateMachineSqlGuard())->protectConnection($db, ['crm.crm_deals' => ['status', 'stage_id']]);
            $this->expectException(DirectStateMutationException::class);
            $db->update($sql, [$deal['id']]);
        } finally {
            $db->rollBack();
        }
    }

    public function testManualValuesSurviveAnOpenMoveAndAnOrderPreventsReopen(): void
    {
        $pdo = self::runtime();
        [$db, , , $stages] = $this->sales($pdo);
        $db->beginTransaction();
        try {
            $this->scope($pdo, $this->companyA);
            [$pipeline, $next, $won] = $this->pipeline($pdo, SalesEntity::Deal);
            $deal = $stages->initialize(SalesEntity::Deal, $pipeline, [
                'title' => 'Deal', 'owner_id' => $this->actor, 'probability_is_manual' => true, 'forecast_is_manual' => true,
            ]);
            self::sql($pdo, "UPDATE crm.crm_deals SET win_probability = 73, forecast_category = 'commit' WHERE id = ?", [$deal['id']]);
            $deal = $stages->move(SalesEntity::Deal, $deal, $next, 1, null, null, null, false);
            self::assertSame(73, (int) $deal['win_probability']);
            self::assertSame('commit', $deal['forecast_category']);
            $deal = $stages->move(SalesEntity::Deal, $deal, $won, 2, null, null, null, false);
            self::assertSame(100, (int) $deal['win_probability']);
            self::assertTrue($deal['fx_snapshot_locked']);
            self::sql($pdo, 'UPDATE crm.crm_deals SET commerz_order_id = ? WHERE id = ?', [UuidV7::generate(), $deal['id']]);
            try {
                $stages->move(SalesEntity::Deal, $deal, $next, 3, null, 'Reopen', null, true);
                self::fail('A deal with a linked order must stay closed.');
            } catch (DomainProblem $error) {
                self::assertSame('sales.deal_locked_by_order', $error->errorCode);
                self::assertSame(409, $error->httpStatus());
            }
        } finally {
            $db->rollBack();
        }
    }

    public function testEveryEntityKeepsOneOpenHistoryRowWithMonotonicExit(): void
    {
        $pdo = self::runtime();
        [$db, , , $stages] = $this->sales($pdo);
        $db->beginTransaction();
        try {
            $this->scope($pdo, $this->companyA);
            foreach (SalesEntity::cases() as $entity) {
                [$pipeline, $next] = $this->pipeline($pdo, $entity);
                $fields = $entity === SalesEntity::Request ? ['subject' => 'Intake', 'intake_channel' => 'api'] : ['title' => 'Sale'];
                $record = $stages->initialize($entity, $pipeline, $fields + ['owner_id' => $this->actor]);
                self::sql($pdo, "UPDATE crm.crm_stage_history SET entered_at = clock_timestamp() + interval '1 day'
                    WHERE entity_id = ?", [$record['id']]);
                $stages->move($entity, $record, $next, 1, null, null, null, false);
                $visits = self::sql($pdo, 'SELECT entered_at, exited_at, dwell_time_seconds FROM crm.crm_stage_history
                    WHERE entity_type = ? AND entity_id = ? ORDER BY visit_seq', [$entity->value, $record['id']])->fetchAll();
                self::assertCount(2, $visits);
                self::assertSame($visits[0]['entered_at'], $visits[0]['exited_at']);
                self::assertSame($visits[0]['exited_at'], $visits[1]['entered_at']);
                self::assertNull($visits[1]['exited_at']);
            }
        } finally {
            $db->rollBack();
        }
    }
}
