<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Unit;

use FlexCrm\Modules\Workflows\Domain\Graph\GraphValidator;
use Flex\Kernel\Problem\DomainProblem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Safety20GraphValidatorTenVectorsTest extends TestCase
{
    #[DataProvider('invalidGraphs')]
    public function testRejectsInvalidGraph(array $graph, string $code): void
    {
        try {
            self::validate($graph);
            self::fail("Expected DomainProblem with code {$code}.");
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame($code, $problem->errorCode);
        }
    }

    public static function invalidGraphs(): iterable
    {
        $simple = self::chain(2);
        yield 'missing start' => [[
            'nodes' => [['id' => 'end', 'type' => 'end']], 'edges' => [],
        ], 'workflows.graph_invalid_terminals'];
        yield 'dead end' => [['edges' => []] + $simple, 'workflows.graph_dead_end'];
        yield '101 nodes' => [self::chain(101), 'workflows.graph_quota_exceeded'];
        yield '201 edges' => [['edges' => array_fill(0, 201, $simple['edges'][0])] + $simple, 'workflows.graph_quota_exceeded'];
        yield 'depth 31' => [self::chain(31), 'workflows.graph_quota_exceeded'];
        $fork = ['nodes' => [['id' => 'start', 'type' => 'start'], ['id' => 'fork', 'type' => 'fork', 'join' => 'join'],
            ['id' => 'join', 'type' => 'join'], ['id' => 'end', 'type' => 'end']],
            'edges' => [['from' => 'start', 'to' => 'fork'], ['from' => 'join', 'to' => 'end']]];
        for ($i = 1; $i <= 11; $i++) {
            $id = 'branch'.$i;
            $fork['nodes'][] = ['id' => $id, 'type' => 'action', 'action' => 'emit_event'];
            $fork['edges'][] = ['from' => 'fork', 'to' => $id];
            $fork['edges'][] = ['from' => $id, 'to' => 'join'];
        }
        yield 'fork 11' => [$fork, 'workflows.graph_quota_exceeded'];
        $approval = self::chain(3);
        $approval['nodes'][1] = ['id' => 'n2', 'type' => 'approval', 'approvers' => [['type' => 'role', 'role' => 'unknown']]];
        yield 'unknown approver role' => [$approval, 'workflows.graph_invalid_approver'];
        $deep = ['value' => true];
        for ($i = 0; $i < 8; $i++) {
            $deep = ['op' => 'not', 'args' => [$deep]];
        }
        yield 'AST depth 9' => [['filter' => $deep] + $simple, 'workflows.graph_invalid_expr'];
        $wide = ['value' => true];
        for ($i = 0; $i < 5; $i++) {
            $wide = ['op' => 'and', 'args' => [$wide, $wide]];
        }
        $wide = ['op' => 'and', 'args' => [$wide, ['value' => true]]];
        yield 'AST 65 nodes' => [['filter' => $wide] + $simple, 'workflows.graph_invalid_expr'];
        yield '101 in items' => [['filter' => ['op' => 'in', 'args' => [['value' => 'a'], ['list' => array_fill(0, 101, 'a')]]]] + $simple,
            'workflows.graph_invalid_expr'];
    }

    public function testAcceptsMaximumDepthAndBoundedExpressions(): void
    {
        $document = self::chain(30);
        $document['filter'] = ['op' => 'in', 'args' => [['var' => 'subject.code'], ['list' => array_fill(0, 100, 'x')]]];
        self::assertSame('n1', self::validate($document)->start);
    }

    public function testDependencyBanInCrmLockfile(): void
    {
        $lock = json_decode(file_get_contents(dirname(__DIR__, 5).'/apps/crm/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        self::assertNotContains('symfony/expression-language', array_column([...$lock['packages'], ...$lock['packages-dev']], 'name'));
    }

    public static function chain(int $length): array
    {
        $nodes = $edges = [];
        for ($i = 1; $i <= $length; $i++) {
            $nodes[] = ['id' => 'n'.$i, 'type' => $i === 1 ? 'start' : ($i === $length ? 'end' : 'action'), 'action' => 'emit_event'];
            if ($i > 1) {
                $edges[] = ['from' => 'n'.($i - 1), 'to' => 'n'.$i];
            }
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    private static function validate(array $graph): \FlexCrm\Modules\Workflows\Domain\Graph\WorkflowGraph
    {
        return (new GraphValidator())->validate($graph, ['subject.code' => 'string'],
            static fn (string $role): bool => $role === 'reviewer', ['emit_event']);
    }
}
