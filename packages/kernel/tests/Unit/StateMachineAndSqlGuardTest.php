<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\StateMachine\InvalidTransitionException;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use FlexChassis\Kernel\Tests\Support\FakePgConnection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StateMachineAndSqlGuardTest extends TestCase
{
    public function test_single_write_path_enforces_graph_and_sql_guard(): void
    {
        $graph = TransitionGraph::fromArray([
            'open' => ['review', 'won', 'lost'],
            'review' => ['open', 'won'],
            'won' => [],
            'lost' => ['open'],
        ]);

        $guard = new StateMachineSqlGuard;
        $db = new FakePgConnection;
        $sm = new StateMachine($graph, $guard, $db);

        $entity = new class
        {
            public string $status = 'open';
        };

        // Direct UPDATE outside StateMachine::fire() MUST be rejected
        $db->beginTransaction();
        try {
            $guard->assertQueryAllowed("UPDATE crm.deals SET status = 'won' WHERE id = '1'", $db);
            $this->fail('Expected DirectStateMutationException for raw UPDATE status.');
        } catch (DirectStateMutationException) {
            $this->addToAssertionCount(1);
        }

        // Unrelated non-state UPDATE is permitted
        $guard->assertQueryAllowed("UPDATE crm.deals SET title = 'Updated Title' WHERE id = '1'", $db);

        // Authorized transition via StateMachine::fire() activates SQL guard + TX-local GUC token
        $capturedToken = $sm->fire($entity, 'won', function (object $target, string $next, string $token) use ($guard, $db): string {
            $guard->assertQueryAllowed("UPDATE crm.deals SET status = 'won' WHERE id = '1'", $db);
            $this->assertTrue($guard->isActive($db));
            $this->assertSame($token, $db->transactionGucs[StateMachineSqlGuard::DEFAULT_GUC_NAME] ?? null);
            $target->status = $next;

            return $token;
        });

        $this->assertNotEmpty($capturedToken);
        $this->assertSame('won', $entity->status);
        $this->assertFalse($guard->isActive($db));
        $this->assertSame('', $db->transactionGucs[StateMachineSqlGuard::DEFAULT_GUC_NAME] ?? null);

        // Subsequent direct status mutation in the SAME TX after fire() exits is rejected again!
        try {
            $guard->assertQueryAllowed("UPDATE crm.deals SET status = 'open' WHERE id = '1'", $db);
            $this->fail('Expected DirectStateMutationException after StateMachine::fire() left.');
        } catch (DirectStateMutationException) {
            $this->addToAssertionCount(1);
        }

        // Disallowed transition ('won' -> 'open') fails before guard or callback runs
        try {
            $sm->fire($entity, 'open', static function (): void {
                throw new RuntimeException('Should never execute');
            });
            $this->fail('Expected InvalidTransitionException.');
        } catch (InvalidTransitionException $e) {
            $this->assertSame('won', $e->fromState);
            $this->assertSame('open', $e->toState);
            $this->assertFalse($guard->isActive($db));
        } finally {
            $db->rollBack();
        }
    }

    public function test_upsert_on_conflict_direct_status_mutation_is_blocked_outside_fire(): void
    {
        $guard = new StateMachineSqlGuard;

        $this->expectException(DirectStateMutationException::class);
        $guard->assertQueryAllowed(
            "INSERT INTO tasks.items (id, status) VALUES ('1', 'open') ON CONFLICT (id) DO UPDATE SET status = EXCLUDED.status"
        );
    }
}
