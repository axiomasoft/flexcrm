<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Tests\Unit;

use FlexCrm\Modules\DynamicProcesses\Application\Approval\AbsenceLookup;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\Services\ApproverResolver;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\DelegationChain;
use FlexCrm\Modules\DynamicProcesses\Domain\Approval\WeightedQuorum;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApprovalRulesTest extends TestCase
{
    #[DataProvider('topologies')]
    public function testTopologyUsesWeightedShortCircuit(string $topology, array $statuses, string $result): void
    {
        $spec = self::spec($topology);
        $slots = array_map(static fn (string $status): object => (object) ['status' => $status, 'weight' => 1], $statuses);
        self::assertSame($result, (new WeightedQuorum())->outcome($slots, $spec->quorum));
    }

    public static function topologies(): iterable
    {
        yield 'sequential waits on queued' => ['sequential', ['approved', 'queued', 'queued'], 'pending'];
        yield 'sequential cannot recover a rejection' => ['sequential', ['rejected', 'queued', 'queued'], 'rejected'];
        yield 'parallel all waits' => ['parallel_all', ['approved', 'approved', 'pending'], 'pending'];
        yield 'parallel all unanimous' => ['parallel_all', ['approved', 'approved', 'approved'], 'approved'];
        yield 'parallel any first approval wins' => ['parallel_any', ['rejected', 'approved', 'pending'], 'approved'];
        yield 'quorum 2/3 succeeds' => ['quorum', ['approved', 'approved', 'pending'], 'approved'];
        yield 'quorum impossible fails early' => ['quorum', ['rejected', 'rejected', 'pending'], 'rejected'];
    }

    public function testUnequalWeightsMeetQuorumWithOneVote(): void
    {
        self::assertSame('approved', (new WeightedQuorum())->outcome([
            (object) ['status' => 'approved', 'weight' => 3],
            (object) ['status' => 'pending', 'weight' => 1],
            (object) ['status' => 'queued', 'weight' => 1],
        ], 3));
    }

    public function testDelegationCycleReturns422(): void
    {
        $this->expectExceptionMessage('approval_delegation_cycle');
        DelegationChain::extend(['B'], 'A', 'B', 'A');
    }

    public function testDelegationDepthFourthHopFails(): void
    {
        $this->expectExceptionMessage('approval_delegation_depth_exceeded');
        DelegationChain::extend(['B', 'C', 'D'], 'A', 'D', 'E');
    }

    public function testSoDUsesNextActiveHead(): void
    {
        $absences = $this->createStub(AbsenceLookup::class);
        $directory = $this->createStub(ApproverDirectory::class);
        $directory->method('candidates')->willReturn(['initiator', 'vacant', 'ancestor']);
        $directory->method('isActive')->willReturnCallback(static fn ($db, $company, $user): bool => $user === 'ancestor');
        $db = $this->createStub(ConnectionInterface::class);
        $slots = (new ApproverResolver($directory, $absences))->local($db, 'company', 'initiator', null,
            ApprovalSpec::parse(['approvers' => [['type' => 'department_head']]], static fn (): bool => false));
        self::assertSame('ancestor', $slots[0]['effective_user_id']);
    }

    public function testExhaustedSoDChainFailsClosed(): void
    {
        $directory = $this->createStub(ApproverDirectory::class);
        $directory->method('candidates')->willReturn(['initiator']);
        $directory->method('isActive')->willReturn(true);
        $this->expectExceptionMessage('NO_ELIGIBLE_APPROVER');
        (new ApproverResolver($directory, $this->createStub(AbsenceLookup::class)))->local(
            $this->createStub(ConnectionInterface::class), 'company', 'initiator', null,
            ApprovalSpec::parse(['approvers' => [['type' => 'department_head']]], static fn (): bool => false));
    }

    public function testOutOfOfficeChainCycleFailsClosed(): void
    {
        $directory = $this->createStub(ApproverDirectory::class);
        $directory->method('candidates')->willReturn(['A']);
        $directory->method('isActive')->willReturn(true);
        $absence = $this->createStub(AbsenceLookup::class);
        $absence->method('active')->willReturnCallback(static fn ($company, $user): array => ['id' => $user, 'deputy_id' => $user === 'A' ? 'B' : 'A']);
        $db = $this->createStub(ConnectionInterface::class);
        $this->expectExceptionMessage('OOO_CHAIN_CYCLE');
        (new ApproverResolver($directory, $absence))->prepare(static fn ($read) => $read($db), 'company', 'initiator', null,
            ApprovalSpec::parse(['approvers' => [['type' => 'department_head']]], static fn (): bool => false));
    }

    private static function spec(string $topology): ApprovalSpec
    {
        return ApprovalSpec::parse([
            'topology' => $topology, 'quorum_weight' => 2,
            'approvers' => array_map(static fn (int $i): array => [
                'type' => 'user', 'user_id' => sprintf('00000000-0000-7000-8000-%012d', $i),
            ], [1, 2, 3]),
        ], static fn (): bool => false);
    }
}
