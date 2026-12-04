<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Application\Actions\SubmitApprovalDecisionAction;
use FlexCrm\Modules\Workflows\Application\Actions\SubmitApprovalDecisionInput;
use FlexCrm\Modules\Workflows\Application\Services\DagAcyclicityValidator;
use FlexCrm\Modules\Workflows\Application\Services\SodConflictEvaluator;
use FlexCrm\Modules\Workflows\Domain\Contracts\ApprovalBallotRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\OooDelegationRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowExecutionRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\ApprovalBallot;
use FlexCrm\Modules\Workflows\Domain\Entities\OooDelegation;
use FlexCrm\Modules\Workflows\Domain\Entities\StepToken;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowExecution;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

final class DagAcyclicityAndSodEvaluatorTest extends TestCase
{
    public function testAcceptsParallelDagUpToDepth64And200Nodes(): void
    {
        $validator = new DagAcyclicityValidator();

        // Parallel fork/join DAG within limits
        $parallel = [
            'nodes' => [
                ['id' => 'start', 'type' => 'start'],
                ['id' => 'fork', 'type' => 'fork'],
                ['id' => 'branch_a', 'type' => 'approval'],
                ['id' => 'branch_b', 'type' => 'approval'],
                ['id' => 'join', 'type' => 'join'],
                ['id' => 'end', 'type' => 'end'],
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'fork'],
                ['from' => 'fork', 'to' => 'branch_a'],
                ['from' => 'fork', 'to' => 'branch_b'],
                ['from' => 'branch_a', 'to' => 'join'],
                ['from' => 'branch_b', 'to' => 'join'],
                ['from' => 'join', 'to' => 'end'],
            ],
        ];
        $res = $validator->validate($parallel);
        self::assertSame(6, $res['node_count']);
        self::assertSame(5, $res['max_depth']);

        // Exact boundary: depth 64
        $depth64 = $this->buildChain(64);
        $res64 = $validator->validate($depth64);
        self::assertSame(64, $res64['max_depth']);

        // Exact boundary: 200 nodes (fan-out from start so depth=3, nodes=200)
        $nodes200 = $this->buildFanOut(200);
        $res200 = $validator->validate($nodes200);
        self::assertSame(200, $res200['node_count']);
    }

    public function testRejectsCyclicGraphDepth65And201NodesWith422DagInvalid(): void
    {
        $validator = new DagAcyclicityValidator();

        // 1. Cycle
        $cyclic = [
            'nodes' => [
                ['id' => 'start', 'type' => 'start'],
                ['id' => 'a', 'type' => 'action'],
                ['id' => 'b', 'type' => 'action'],
                ['id' => 'end', 'type' => 'end'],
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'a'],
                ['from' => 'a', 'to' => 'b'],
                ['from' => 'b', 'to' => 'a'],
                ['from' => 'b', 'to' => 'end'],
            ],
        ];
        $this->assertDagInvalid(static fn () => $validator->validate($cyclic));

        // 2. Depth 65
        $this->assertDagInvalid(fn () => $validator->validate($this->buildChain(65)));

        // 3. 201 nodes
        $this->assertDagInvalid(fn () => $validator->validate($this->buildFanOut(201)));
    }

    public function testSodBlocksDirectAndOooDelegatedSelfApprovalWith403(): void
    {
        $companyId = UuidV7::generate();
        $requesterId = UuidV7::generate();
        $approverA = UuidV7::generate();
        $deputyB = UuidV7::generate();

        $oooRepo = new InMemoryOooDelegationRepo([
            new OooDelegation(
                id: UuidV7::generate(),
                companyId: $companyId,
                delegatorUserId: $approverA,
                delegateUserId: $deputyB,
                startsAt: new DateTimeImmutable('-1 day'),
                endsAt: new DateTimeImmutable('+1 day'),
            ),
            // Chain loops back to requester: deputyB -> requesterId
            new OooDelegation(
                id: UuidV7::generate(),
                companyId: $companyId,
                delegatorUserId: $deputyB,
                delegateUserId: $requesterId,
                startsAt: new DateTimeImmutable('-1 day'),
                endsAt: new DateTimeImmutable('+1 day'),
            ),
        ]);

        $evaluator = new SodConflictEvaluator($oooRepo);

        // Negative 1: Direct self-approval
        try {
            $_res = $evaluator->assertNoSodConflict($companyId, $requesterId, $requesterId);
            self::fail('Expected 403 workflows.sod_violation on direct self-approval.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('workflows.sod_violation', $problem->errorCode);
        }

        // Negative 2: OOO chain resolves back to requester -> blocked with 403 workflows.sod_violation
        try {
            $_res = $evaluator->assertNoSodConflict($companyId, $requesterId, $approverA);
            self::fail('Expected 403 workflows.sod_violation on OOO chain resolving to requester.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('workflows.sod_violation', $problem->errorCode);
        }

        // Positive: clean OOO delegation (approverC -> deputyD, neither is requester) passes + SubmitApprovalDecisionAction tallies weighted quorum
        $approverC = UuidV7::generate();
        $deputyD = UuidV7::generate();
        $oooRepo->save(new OooDelegation(
            id: UuidV7::generate(),
            companyId: $companyId,
            delegatorUserId: $approverC,
            delegateUserId: $deputyD,
            startsAt: new DateTimeImmutable('-1 day'),
            endsAt: new DateTimeImmutable('+1 day'),
        ));

        $sodResult = $evaluator->assertNoSodConflict($companyId, $requesterId, $approverC, actingUserId: $deputyD);
        self::assertSame($deputyD, $sodResult['effective_approver_id']);
        self::assertSame([$approverC, $deputyD], $sodResult['delegation_chain']);

        $execId = UuidV7::generate();
        $ballotId = UuidV7::generate();
        $lowWeightBallotId = UuidV7::generate();
        $lowWeightApprover = UuidV7::generate();
        $ballots = new InMemoryBallotRepo([
            new ApprovalBallot($ballotId, $companyId, $execId, 'step_1', $requesterId, $approverC, weight: 3),
            new ApprovalBallot($lowWeightBallotId, $companyId, $execId, 'step_1', $requesterId, $lowWeightApprover, weight: 1),
        ]);
        $executions = new InMemoryExecutionRepo([
            new WorkflowExecution(
                $execId,
                $companyId,
                UuidV7::generate(),
                1,
                'sales.deal',
                UuidV7::generate(),
                $requesterId,
                state: 'waiting_approval',
                context: ['step_quorums' => ['step_1' => 3]],
            ),
        ]);

        $completedEmitted = false;
        $action = new SubmitApprovalDecisionAction(
            ballots: $ballots,
            executions: $executions,
            sodEvaluator: $evaluator,
            onExecutionCompleted: static function () use (&$completedEmitted): void {
                $completedEmitted = true;
            },
        );

        // Negative: weight-1 approver cannot unilaterally finalize a step with server-side quorum 3
        $lowOut = $action->execute(
            new SubmitApprovalDecisionInput($lowWeightBallotId, 'approved', 'Partial vote'),
            $this->makeContext($companyId, $lowWeightApprover),
        );
        self::assertSame('pending', $lowOut->quorumOutcome);
        self::assertSame('waiting_approval', $lowOut->executionState);
        self::assertFalse($lowOut->completedEventEmitted);
        self::assertFalse($completedEmitted);

        // Positive: weight-3 OOO deputy vote reaches authoritative server-side quorum 3 -> completed
        $ctx = $this->makeContext($companyId, $deputyD);
        $out = $action->execute(new SubmitApprovalDecisionInput($ballotId, 'approved', 'LGTM'), $ctx);

        self::assertSame('approved', $out->quorumOutcome);
        self::assertSame('completed', $out->executionState);
        self::assertTrue($out->completedEventEmitted);
        self::assertTrue($completedEmitted);
    }

    private function assertDagInvalid(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected 422 workflows.dag_invalid.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('workflows.dag_invalid', $problem->errorCode);
        }
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private function buildChain(int $length): array
    {
        $nodes = [];
        $edges = [];
        for ($i = 1; $i <= $length; ++$i) {
            $type = $i === 1 ? 'start' : ($i === $length ? 'end' : 'action');
            $nodes[] = ['id' => 'n'.$i, 'type' => $type];
            if ($i > 1) {
                $edges[] = ['from' => 'n'.($i - 1), 'to' => 'n'.$i];
            }
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private function buildFanOut(int $totalNodes): array
    {
        $nodes = [['id' => 'start', 'type' => 'start'], ['id' => 'end', 'type' => 'end']];
        $edges = [];
        for ($i = 1; $i <= $totalNodes - 2; ++$i) {
            $nid = 'b'.$i;
            $nodes[] = ['id' => $nid, 'type' => 'action'];
            $edges[] = ['from' => 'start', 'to' => $nid];
            $edges[] = ['from' => $nid, 'to' => 'end'];
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    private function makeContext(string $companyId, string $actorId): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(UuidV7::generate()),
            activeCompanyId: SdkUuidV7::fromString($companyId),
            companyMode: 'single',
            visibleCompanyIds: [$companyId],
            actorUserId: SdkUuidV7::fromString($actorId),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: 5_000_000_000,
            channel: 'in_process',
        );
    }
}

final class InMemoryOooDelegationRepo implements OooDelegationRepository
{
    /** @param list<OooDelegation> $items */
    public function __construct(private array $items = []) {}

    public function listActiveForDelegator(string $companyId, string $delegatorUserId, DateTimeImmutable $at): array
    {
        return array_values(array_filter(
            $this->items,
            static fn (OooDelegation $d): bool => $d->companyId === $companyId && $d->delegatorUserId === $delegatorUserId && $d->isActiveAt($at),
        ));
    }

    public function listActiveForDelegate(string $companyId, string $delegateUserId, DateTimeImmutable $at): array
    {
        return array_values(array_filter(
            $this->items,
            static fn (OooDelegation $d): bool => $d->companyId === $companyId && $d->delegateUserId === $delegateUserId && $d->isActiveAt($at),
        ));
    }

    public function save(OooDelegation $delegation): OooDelegation
    {
        $this->items[] = $delegation;

        return $delegation;
    }
}

final class InMemoryBallotRepo implements ApprovalBallotRepository
{
    /** @var array<string, ApprovalBallot> */
    private array $items = [];

    /** @param list<ApprovalBallot> $seed */
    public function __construct(array $seed = [])
    {
        foreach ($seed as $b) {
            $this->items[$b->id] = $b;
        }
    }

    public function findById(string $companyId, string $ballotId): ?ApprovalBallot
    {
        $b = $this->items[$ballotId] ?? null;

        return $b !== null && $b->companyId === $companyId ? $b : null;
    }

    public function listByExecutionStep(string $companyId, string $executionId, string $stepKey): array
    {
        return array_values(array_filter(
            $this->items,
            static fn (ApprovalBallot $b): bool => $b->companyId === $companyId && $b->executionId === $executionId && $b->stepKey === $stepKey,
        ));
    }

    public function listPendingForApprover(string $companyId, string $approverUserId, int $limit = 50): array
    {
        return array_slice(array_values(array_filter(
            $this->items,
            static fn (ApprovalBallot $b): bool => $b->companyId === $companyId && $b->approverUserId === $approverUserId && $b->decision === null,
        )), 0, $limit);
    }

    public function save(ApprovalBallot $ballot): ApprovalBallot
    {
        $this->items[$ballot->id] = $ballot;

        return $ballot;
    }
}

final class InMemoryExecutionRepo implements WorkflowExecutionRepository
{
    /** @var array<string, WorkflowExecution> */
    private array $items = [];

    /** @param list<WorkflowExecution> $seed */
    public function __construct(array $seed = [])
    {
        foreach ($seed as $e) {
            $this->items[$e->id] = $e;
        }
    }

    public function findById(string $companyId, string $executionId): ?WorkflowExecution
    {
        $e = $this->items[$executionId] ?? null;

        return $e !== null && $e->companyId === $companyId ? $e : null;
    }

    public function save(WorkflowExecution $execution): WorkflowExecution
    {
        $this->items[$execution->id] = $execution;

        return $execution;
    }

    public function updateState(WorkflowExecution $execution, string $targetState, ?string $finishedAtIso = null): WorkflowExecution
    {
        $execution->state = $targetState;
        $execution->finishedAtIso = $finishedAtIso;
        $this->items[$execution->id] = $execution;

        return $execution;
    }

    public function claimNextActiveToken(string $companyId, string $executionId): ?StepToken
    {
        return null;
    }

    public function saveToken(StepToken $token): StepToken
    {
        return $token;
    }

    public function listTokens(string $companyId, string $executionId): array
    {
        return [];
    }
}
