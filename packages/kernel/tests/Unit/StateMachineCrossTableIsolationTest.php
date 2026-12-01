<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\Sql\SqlStatementAnalyzer;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use FlexChassis\Kernel\Tests\Support\FakePgConnection;
use PHPUnit\Framework\TestCase;

final class StateMachineCrossTableIsolationTest extends TestCase
{
    public function test_allows_authorized_table_and_blocks_cross_table_mutation_inside_run_guarded(): void
    {
        $guard = new StateMachineSqlGuard;
        $db = new FakePgConnection;
        $db->beginTransaction();

        try {
            $guard->runGuarded('deal', ['sales.deals'], function () use ($guard, $db): void {
                // Authorized qualified and matching unqualified table updates succeed
                $guard->assertQueryAllowed("UPDATE sales.deals SET status = 'won' WHERE id = '1'", $db);
                $guard->assertAnalysisAllowed(
                    SqlStatementAnalyzer::analyze("UPDATE deals SET stage_id = 'closed' WHERE id = '1'"),
                    $db,
                );

                // Cross-table status mutation MUST be rejected even while deal transition is open
                try {
                    $guard->assertQueryAllowed("UPDATE tasks.items SET status = 'done' WHERE id = '2'", $db);
                    $this->fail('Expected cross-table UPDATE tasks.items to be blocked.');
                } catch (DirectStateMutationException) {
                    $this->addToAssertionCount(1);
                }

                // Different schema with same table short name MUST also be rejected
                try {
                    $guard->assertQueryAllowed("UPDATE archive.deals SET status = 'won' WHERE id = '1'", $db);
                    $this->fail('Expected cross-schema UPDATE archive.deals to be blocked.');
                } catch (DirectStateMutationException) {
                    $this->addToAssertionCount(1);
                }
            }, $db);
        } finally {
            $db->rollBack();
        }
    }

    public function test_forbids_wildcard_and_empty_allowed_tables(): void
    {
        $guard = new StateMachineSqlGuard;
        $graph = TransitionGraph::fromArray(['open' => ['won']]);

        foreach ([['*'], [], ['sales.*'], ['']] as $invalidTables) {
            try {
                $guard->runGuarded('deal', $invalidTables, static fn (): null => null);
                $this->fail('Expected DirectStateMutationException for invalid allowedTables.');
            } catch (DirectStateMutationException) {
                $this->addToAssertionCount(1);
            }

            try {
                new StateMachine($graph, $guard, $invalidTables);
                $this->fail('Expected StateMachine constructor to reject invalid allowedTables.');
            } catch (DirectStateMutationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_leave_rejects_mismatched_guc_name_and_mismatched_token(): void
    {
        $guard = new StateMachineSqlGuard;
        $db = new FakePgConnection;
        $db->beginTransaction();

        try {
            $token = '0123456789abcdef0123456789abcdef';
            $guard->enter('deal', ['sales.deals'], $token, $db, StateMachineSqlGuard::DEFAULT_GUC_NAME);

            try {
                $guard->leave($db, 'other.guc', $token);
                $this->fail('Expected DirectStateMutationException on mismatched GUC name.');
            } catch (DirectStateMutationException) {
                $this->assertTrue($guard->isActive($db));
            }

            try {
                $guard->leave($db, StateMachineSqlGuard::DEFAULT_GUC_NAME, 'wrong-token');
                $this->fail('Expected DirectStateMutationException on mismatched guard token.');
            } catch (DirectStateMutationException) {
                $this->assertTrue($guard->isActive($db));
            }

            $guard->leave($db, StateMachineSqlGuard::DEFAULT_GUC_NAME, $token);
            $this->assertFalse($guard->isActive($db));
        } finally {
            $db->rollBack();
        }
    }

    public function test_separate_guard_instances_are_strictly_isolated_with_zero_shared_static_state(): void
    {
        $guardA = new StateMachineSqlGuard;
        $guardB = new StateMachineSqlGuard;
        $db = new FakePgConnection;
        $db->beginTransaction();

        try {
            $guardA->runGuarded('deal', ['sales.deals'], function () use ($guardA, $guardB, $db): void {
                $this->assertTrue($guardA->isActive($db));
                $this->assertFalse($guardB->isActive($db));

                $guardA->assertQueryAllowed("UPDATE sales.deals SET status = 'won' WHERE id = '1'", $db);

                $this->expectException(DirectStateMutationException::class);
                $guardB->assertQueryAllowed("UPDATE sales.deals SET status = 'won' WHERE id = '1'", $db);
            }, $db);
        } finally {
            $db->rollBack();
        }
    }

    public function test_preserves_quoted_identifier_case_in_allowed_and_protected_table_comparisons(): void
    {
        $guard = new StateMachineSqlGuard;
        $db = new FakePgConnection;
        $db->beginTransaction();

        try {
            $guard->runGuarded('custom', ['"MySchema"."MyTable"'], function () use ($guard, $db): void {
                $guard->assertQueryAllowed('UPDATE "MySchema"."MyTable" SET status = \'won\' WHERE id = 1', $db);
                $guard->assertQueryAllowed('UPDATE "MyTable" SET status = \'won\' WHERE id = 1', $db);

                try {
                    $guard->assertQueryAllowed('UPDATE myschema.mytable SET status = \'won\' WHERE id = 1', $db);
                    $this->fail('Expected lowercase unquoted table not to match quoted mixed-case allowed table.');
                } catch (DirectStateMutationException) {
                    $this->addToAssertionCount(1);
                }
            }, $db);

            $this->expectException(DirectStateMutationException::class);
            $guard->assertQueryAllowed(
                'UPDATE "MySchema"."MyTable" SET status = \'closed\' WHERE id = 1',
                $db,
                ['"MySchema"."MyTable"' => ['status']],
            );
        } finally {
            $db->rollBack();
        }
    }

    public function test_state_machine_preserves_mixed_case_quoted_allowed_tables_and_prevents_dot_collisions(): void
    {
        $graph = TransitionGraph::fromArray(['open' => ['won']]);
        $guard = new StateMachineSqlGuard;
        $db = new FakePgConnection;
        $db->beginTransaction();

        try {
            $sm = (new StateMachine($graph, $guard, ['"MySchema"."MyTable"']))->onConnection($db);
            $entity = (object) ['status' => 'open'];

            $sm->fire($entity, 'won', function () use ($guard, $db): void {
                $guard->assertQueryAllowed('UPDATE "MySchema"."MyTable" SET status = \'won\' WHERE id = 1', $db);
                $guard->assertQueryAllowed('UPDATE "MyTable" SET status = \'won\' WHERE id = 1', $db);

                try {
                    $guard->assertQueryAllowed('UPDATE myschema.mytable SET status = \'won\' WHERE id = 1', $db);
                    $this->fail('Expected lowercased table not to match quoted mixed-case StateMachine allowed table.');
                } catch (DirectStateMutationException) {
                    $this->addToAssertionCount(1);
                }
            });

            $guard->runGuarded('dotted', ['"a.b"."c"', '"my"."x.deals"'], function () use ($guard, $db): void {
                $guard->assertQueryAllowed('UPDATE "a.b"."c" SET status = \'won\' WHERE id = 1', $db);
                $guard->assertQueryAllowed('UPDATE "c" SET status = \'won\' WHERE id = 1', $db);

                foreach ([
                    'UPDATE "a"."b.c" SET status = \'won\' WHERE id = 1',
                    'UPDATE "b.c" SET status = \'won\' WHERE id = 1',
                    'UPDATE deals SET status = \'won\' WHERE id = 1',
                ] as $blockedSql) {
                    try {
                        $guard->assertQueryAllowed($blockedSql, $db);
                        $this->fail('Expected dotted identifier collision to be blocked: '.$blockedSql);
                    } catch (DirectStateMutationException) {
                        $this->addToAssertionCount(1);
                    }
                }
            }, $db);
        } finally {
            $db->rollBack();
        }
    }
}
