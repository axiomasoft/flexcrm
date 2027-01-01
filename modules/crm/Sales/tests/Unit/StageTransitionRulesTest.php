<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use Flex\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Stage\StageTransitionRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

final class StageTransitionRulesTest extends TestCase
{
    public function testOpenMovePreservesManualForecastAndProbability(): void
    {
        $rules = new StageTransitionRules();
        $changes = $rules->dealChanges(self::deal(), self::openStage(), null, null, false);
        self::assertArrayNotHasKey('win_probability', $changes);
        self::assertArrayNotHasKey('forecast_category', $changes);
    }

    public function testClosingOverridesManualForecastAndLocksFx(): void
    {
        $rules = new StageTransitionRules();
        $changes = $rules->dealChanges(self::deal(), ['semantics' => 'won'], null, null, false);
        self::assertSame(100, $changes['win_probability']);
        self::assertSame('closed_won', $changes['forecast_category']);
        self::assertTrue($changes['fx_snapshot_locked']);
    }

    #[DataProvider('blockedDeals')]
    public function testDealGuards(array $changes, array $target, ?string $reason, bool $authorized, string $expected): void
    {
        try {
            (new StageTransitionRules())->dealChanges($changes + self::deal(), $target + self::openStage(), $reason, null, $authorized);
            self::fail('Expected the stage gate to reject the transition.');
        } catch (DomainProblem $error) {
            self::assertSame($expected, $error->errorCode);
        }
    }

    public static function blockedDeals(): iterable
    {
        yield 'linked order' => [['status' => 'won', 'commerz_order_id' => 'order'], [], 'needed', true, 'sales.deal_locked_by_order'];
        yield 'workflow' => [['pending_gate_stage_id' => 'blocked'], [], null, false, 'sales.stage_workflow_gate_pending'];
        yield 'loss reason' => [[], ['semantics' => 'lost'], null, true, 'sales.lost_reason_required'];
        yield 'reopen reason' => [['status' => 'won'], [], '', true, 'sales.deal_reopen_invalid'];
        yield 'reopen permission' => [['status' => 'won'], [], 'needed', false, 'sales.authorization_denied'];
    }

    public function testStrictGraphRejectsUnlinkedStage(): void
    {
        $this->expectException(DomainProblem::class);
        (new StageTransitionRules())->checkTopology(
            ['pipeline_id' => 'p', 'transition_mode' => 'strict_graph', 'allowed_next_stage_ids' => ['next']],
            ['pipeline_id' => 'p', 'id' => 'other'], false,
        );
    }

    public function testRequiredNestedFieldAcceptsZeroAndRejectsBlank(): void
    {
        $rules = new StageTransitionRules();
        $stage = ['gate_config' => ['required_fields' => ['custom_fields.count']]];
        $rules->checkRequiredFields(['custom_fields' => ['count' => 0]], $stage);
        $this->expectException(DomainProblem::class);
        $rules->checkRequiredFields(['custom_fields' => ['count' => ' ']], $stage);
    }

    private static function deal(): array
    {
        return ['status' => 'open', 'pending_gate_stage_id' => null, 'commerz_order_id' => null,
            'probability_is_manual' => true, 'forecast_is_manual' => true];
    }

    private static function openStage(): array
    {
        return ['semantics' => 'open', 'allow_reopen' => true, 'win_probability' => 90, 'default_forecast_category' => 'commit'];
    }
}
