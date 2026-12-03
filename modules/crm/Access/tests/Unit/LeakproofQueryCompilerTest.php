<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Application\Services\LeakproofQueryCompiler;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledQueryPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Contour 3 Anti-Oracle `LeakproofQueryCompiler` (`ADR-N19`, S05 §3.3 & §3.5).
 */
final class LeakproofQueryCompilerTest extends TestCase
{
    private LeakproofQueryCompiler $compiler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->compiler = new LeakproofQueryCompiler();
    }

    public function testPositiveCompilesReadableFiltersSortsGroupByHavingAndSmartProcessSlots(): void
    {
        $policy = [
            'id' => FieldPolicyMode::ReadOnly,
            'title' => FieldPolicyMode::ReadWrite,
            'status' => FieldPolicyMode::ReadOnly,
            'amount' => FieldPolicyMode::ReadWrite,
            'inn' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => 'inn'],
            'margin' => FieldPolicyMode::Hidden,
        ];

        $plan = $this->compiler->compile(
            spec: [
                'entity_type' => 'sales.deal',
                'select' => ['id', 'title', 'status', 'amount', 'inn', 'margin'],
                'filters' => [
                    ['field' => 'status', 'op' => '=', 'value' => 'open'],
                    ['field' => 'amount', 'op' => 'BETWEEN', 'value' => [1000, 50000]],
                    ['field' => 'title', 'op' => 'LIKE', 'value' => '%Contract%'],
                ],
                'sorts' => [
                    ['field' => 'amount', 'direction' => 'DESC'],
                ],
                'group_by' => ['status'],
                'having' => [
                    ['fn' => 'SUM', 'field' => 'amount', 'op' => '>', 'value' => 10000],
                ],
                'aggregates' => [
                    ['alias' => 'total_amount', 'fn' => 'SUM', 'field' => 'amount'],
                    ['alias' => 'row_count', 'fn' => 'COUNT', 'field' => '*'],
                ],
                'fts_query' => 'Contract',
            ],
            authz: [
                'fls_policy' => $policy,
            ],
        );

        self::assertSame('"id", "title", "status", "amount", "inn"', $plan->selectSql());
        self::assertStringNotContainsString('margin', $plan->selectSql());
        self::assertSame('"status" = ? AND "amount" BETWEEN ? AND ? AND "title" LIKE ?', $plan->whereSql());
        self::assertSame('"amount" DESC', $plan->orderBySql());
        self::assertSame('"status"', $plan->groupBySql());
        self::assertSame('SUM("amount") > ?', $plan->havingSql());
        self::assertSame('SUM("amount") AS "total_amount"', $plan->aggregateExpressions['total_amount']);
        self::assertSame('COUNT(*) AS "row_count"', $plan->aggregateExpressions['row_count']);
        self::assertSame(['open', 1000, 50000, '%Contract%', 10000], $plan->bindings);
        self::assertSame('field_key = ANY(?::text[])', $plan->ftsPredicate);
        self::assertSame(['amount', 'id', 'status', 'title'], $plan->unmaskedReadableFields);
        self::assertNotContains('inn', $plan->unmaskedReadableFields);
        self::assertNotContains('margin', $plan->unmaskedReadableFields);

        // SmartProcesses: compiles strictly onto native leakproof slot_num_* / slot_str_* & sp_field_eav_index
        $spPolicy = [
            'id' => FieldPolicyMode::ReadOnly,
            'claim_sum' => FieldPolicyMode::ReadWrite,
            'claim_code' => FieldPolicyMode::ReadOnly,
            'overflow_tag' => FieldPolicyMode::ReadOnly,
            'hidden_margin' => FieldPolicyMode::Hidden,
        ];
        $spPlan = $this->compiler->compile(
            spec: [
                'entity_type' => 'sp.claims',
                'select' => ['id', 'custom_fields'],
                'filters' => [
                    ['field' => 'claim_sum', 'op' => '>=', 'value' => 5000],
                    ['field' => 'claim_code', 'op' => '=', 'value' => 'CLM-1'],
                    ['field' => 'overflow_tag', 'op' => '=', 'value' => 'urgent'],
                ],
                'sorts' => [
                    ['field' => 'claim_sum', 'direction' => 'ASC'],
                ],
                'smart_process_slot_map' => [
                    'claim_sum' => 'slot_num_1',
                    'claim_code' => 'slot_str_2',
                ],
                'smart_process_eav_fields' => [
                    'overflow_tag' => 'val_text',
                ],
            ],
            authz: ['fls_policy' => $spPolicy],
        );

        self::assertStringContainsString('"slot_num_1" >= ?', $spPlan->whereSql());
        self::assertStringContainsString('"slot_str_2" = ?', $spPlan->whereSql());
        self::assertStringContainsString('smart_process.sp_field_eav_index', $spPlan->whereSql());
        self::assertSame('"slot_num_1" ASC', $spPlan->orderBySql());
        self::assertStringNotContainsString('->>', $spPlan->whereSql());
        self::assertStringNotContainsString('->>', $spPlan->orderBySql());
    }

    public function testPositiveAdaptiveDepartmentTreeSwitchesAt128Threshold(): void
    {
        $policy = ['id' => FieldPolicyMode::ReadOnly, 'title' => FieldPolicyMode::ReadOnly];

        // <= 128 departments -> department_id = ANY(?::uuid[])
        $depts128 = [];
        for ($i = 1; $i <= 128; $i++) {
            $depts128[] = sprintf('0194f3a0-0040-7000-8000-%012d', $i);
        }

        $plan128 = $this->compiler->compile(
            spec: ['entity_type' => 'sales.deal', 'select' => ['id', 'title']],
            authz: [
                'fls_policy' => $policy,
                'visible_dept_ids' => $depts128,
                'org_scope_ltree' => 'root.sales',
            ],
        );

        self::assertSame(CompiledQueryPlan::DEPT_STRATEGY_ANY_UUID_ARRAY, $plan128->departmentStrategy);
        self::assertSame('department_id = ANY(?::uuid[])', $plan128->departmentPredicate);
        self::assertStringContainsString('department_id = ANY(?::uuid[])', $plan128->whereSql());

        // > 128 departments (129) -> dept_path <@ ?::ext.ltree
        $depts129 = [...$depts128, '0194f3a0-0040-7000-8000-000000000129'];

        $plan129 = $this->compiler->compile(
            spec: ['entity_type' => 'sales.deal', 'select' => ['id', 'title']],
            authz: [
                'fls_policy' => $policy,
                'visible_dept_ids' => $depts129,
                'org_scope_ltree' => 'root.sales.west',
            ],
        );

        self::assertSame(CompiledQueryPlan::DEPT_STRATEGY_LTREE_SUBTREE, $plan129->departmentStrategy);
        self::assertSame('dept_path <@ ?::ext.ltree', $plan129->departmentPredicate);
        self::assertContains('root.sales.west', $plan129->bindings);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function antiOracleBlockedClauses(): iterable
    {
        foreach (['margin' => 'Hidden', 'inn' => 'Masked'] as $field => $label) {
            yield "filter = on {$label}" => [$label, ['filters' => [['field' => $field, 'op' => '=', 'value' => '10']]]];
            yield "filter > on {$label}" => [$label, ['filters' => [['field' => $field, 'op' => '>', 'value' => '10']]]];
            yield "filter < on {$label}" => [$label, ['filters' => [['field' => $field, 'op' => '<', 'value' => '10']]]];
            yield "filter BETWEEN on {$label}" => [$label, ['filters' => [['field' => $field, 'op' => 'BETWEEN', 'value' => ['1', '9']]]]];
            yield "filter LIKE on {$label}" => [$label, ['filters' => [['field' => $field, 'op' => 'LIKE', 'value' => '77%']]]];
            yield "filter IN on {$label}" => [$label, ['filters' => [['field' => $field, 'op' => 'IN', 'value' => ['1', '2']]]]];
            yield "filter IS NULL on {$label}" => [$label, ['filters' => [['field' => $field, 'op' => 'IS NULL']]]];
            yield "ORDER BY on {$label}" => [$label, ['sorts' => [['field' => $field, 'direction' => 'ASC']]]];
            yield "GROUP BY on {$label}" => [$label, ['group_by' => [$field]]];
            yield "HAVING on {$label}" => [$label, ['having' => [['fn' => 'SUM', 'field' => $field, 'op' => '>', 'value' => 1]]]];
            yield "SUM aggregate on {$label}" => [$label, ['aggregates' => [['alias' => 's', 'fn' => 'SUM', 'field' => $field]]]];
            yield "AVG aggregate on {$label}" => [$label, ['aggregates' => [['alias' => 'a', 'fn' => 'AVG', 'field' => $field]]]];
            yield "COUNT(col) aggregate on {$label}" => [$label, ['aggregates' => [['alias' => 'c', 'fn' => 'COUNT', 'field' => $field]]]];
        }
    }

    /**
     * @param array<string, mixed> $clauseSpec
     */
    #[DataProvider('antiOracleBlockedClauses')]
    public function testNegativeQueryAntiOracleBlocksHiddenAndMaskedAcrossAllClauses(string $label, array $clauseSpec): void
    {
        $policy = [
            'id' => FieldPolicyMode::ReadOnly,
            'title' => FieldPolicyMode::ReadWrite,
            'inn' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => 'inn'],
            'margin' => FieldPolicyMode::Hidden,
        ];

        /** @var array{entity_type: string, filters?: list<array{field: string, op: string, value?: mixed}>, sorts?: list<array{field: string, direction?: string}>, group_by?: list<string>, having?: list<array{fn: string, field: string, op: string, value: mixed}>, aggregates?: list<array{alias: string, fn: string, field: string}>} $spec */
        $spec = array_merge(['entity_type' => 'sales.deal'], $clauseSpec);

        try {
            $plan = $this->compiler->compile($spec, ['fls_policy' => $policy]);
            self::fail(sprintf('Expected 403 access.fls_oracle_blocked for %s, got SQL "%s".', $label, $plan->whereSql()));
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.fls_oracle_blocked', $problem->errorCode);
        }
    }

    public function testNegativeSharedSavedViewRejectsRestrictedFilterBeforeCountAndDropsHiddenColumnAndMaskedSort(): void
    {
        $policy = [
            'id' => FieldPolicyMode::ReadOnly,
            'title' => FieldPolicyMode::ReadWrite,
            'inn' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => 'inn'],
            'margin' => FieldPolicyMode::Hidden,
        ];

        // 1. Filter on Hidden or Masked -> 403 access.saved_view_filter_restricted BEFORE COUNT(*)
        foreach (['margin', 'inn'] as $restrictedField) {
            $counter = new class {
                public int $countQueries = 0;
            };
            $executeView = function (array $view) use ($policy, $counter): int {
                $sanitized = $this->compiler->sanitizeSharedSavedView($view, $policy);
                $counter->countQueries++;

                return count($sanitized->columns);
            };

            try {
                $executeView([
                    'entity_type' => 'sales.deal',
                    'filters' => [
                        ['combinator' => 'and', 'items' => [
                            ['field' => $restrictedField, 'op' => '>', 'value' => '10'],
                        ]],
                    ],
                    'columns' => ['id', 'title'],
                    'sorts' => [['field' => 'title', 'direction' => 'ASC']],
                ]);
                self::fail(sprintf('Expected 403 access.saved_view_filter_restricted on "%s".', $restrictedField));
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus());
                self::assertSame('access.saved_view_filter_restricted', $problem->errorCode);
            }

            self::assertSame(0, $counter->countQueries, 'COUNT(*) must never execute when SavedView filters on a restricted field.');
        }

        // 2. Hidden column & Masked sort -> silently dropped + fallback ORDER BY id DESC; Masked column retained
        $sanitized = $this->compiler->sanitizeSharedSavedView(
            view: [
                'entity_type' => 'sales.deal',
                'filters' => [
                    ['field' => 'title', 'op' => 'LIKE', 'value' => '%Alpha%'],
                ],
                'columns' => ['id', 'title', 'inn', 'margin'],
                'sorts' => [
                    ['field' => 'inn', 'direction' => 'ASC'],
                ],
            ],
            policy: $policy,
        );

        self::assertSame(['id', 'title', 'inn'], $sanitized->columns);
        self::assertNotContains('margin', $sanitized->columns);
        self::assertSame(1, $sanitized->droppedRestrictedViewColumns);
        self::assertSame(['margin'], $sanitized->droppedColumnKeys);
        self::assertSame(['inn'], $sanitized->maskedColumns);
        self::assertSame(1, $sanitized->droppedRestrictedSorts);
        self::assertSame(['inn'], $sanitized->droppedSortKeys);
        self::assertTrue($sanitized->usedFallbackSort);
        self::assertSame('id DESC', $sanitized->orderBySql);
        self::assertSame([['field' => 'id', 'direction' => 'DESC']], $sanitized->sorts);
    }

    public function testNegativeNonLeakproofJsonbOperatorRejectedInWhereOrderByAndUnmappedSmartProcess(): void
    {
        $policy = [
            'id' => FieldPolicyMode::ReadOnly,
            'title' => FieldPolicyMode::ReadWrite,
            'unmapped_cf' => FieldPolicyMode::ReadWrite,
        ];

        $badSpecs = [
            'WHERE custom_fields->>' => [
                'entity_type' => 'sp.claims',
                'filters' => [['field' => "custom_fields->>'margin'", 'op' => '>', 'value' => '10']],
            ],
            'ORDER BY custom_fields->>' => [
                'entity_type' => 'sp.claims',
                'sorts' => [['field' => "custom_fields->>'title'", 'direction' => 'ASC']],
            ],
            'Unmapped SmartProcess custom field' => [
                'entity_type' => 'sp.claims',
                'filters' => [['field' => 'unmapped_cf', 'op' => '=', 'value' => 'foo']],
            ],
            'Invalid slot map targeting custom_fields->>' => [
                'entity_type' => 'sp.claims',
                'filters' => [['field' => 'unmapped_cf', 'op' => '=', 'value' => 'foo']],
                'smart_process_slot_map' => ['unmapped_cf' => "custom_fields->>'unmapped_cf'"],
            ],
        ];

        foreach ($badSpecs as $caseName => $spec) {
            try {
                $plan = $this->compiler->compile($spec, ['fls_policy' => $policy]);
                self::fail(sprintf('Expected leakproof rejection for "%s", got "%s".', $caseName, $plan->whereSql()));
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus());
                self::assertSame('access.fls_leakproof_violation', $problem->errorCode);
            }
        }
    }
}
