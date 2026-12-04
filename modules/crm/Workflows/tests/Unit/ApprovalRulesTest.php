<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Application\Approval\AbsenceLookup;
use FlexCrm\Modules\Workflows\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\Workflows\Application\Approval\Services\ApproverResolver;
use FlexCrm\Modules\Workflows\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\Workflows\Domain\Approval\DelegationChain;
use FlexCrm\Modules\Workflows\Domain\Approval\WeightedQuorum;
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
        $this->assertThrowsLegacyCode('approval_delegation_cycle', static function (): void {
            DelegationChain::extend(['B'], 'A', 'B', 'A');
        });
    }

    public function testDelegationDepthFourthHopFails(): void
    {
        $this->assertThrowsLegacyCode('approval_delegation_depth_exceeded', static function (): void {
            DelegationChain::extend(['B', 'C', 'D'], 'A', 'D', 'E');
        });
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
        $this->assertThrowsLegacyCode('NO_ELIGIBLE_APPROVER', function () use ($directory): void {
            (new ApproverResolver($directory, $this->createStub(AbsenceLookup::class)))->local(
                $this->createStub(ConnectionInterface::class), 'company', 'initiator', null,
                ApprovalSpec::parse(['approvers' => [['type' => 'department_head']]], static fn (): bool => false));
        });
    }

    public function testOutOfOfficeChainCycleFailsClosed(): void
    {
        $directory = $this->createStub(ApproverDirectory::class);
        $directory->method('candidates')->willReturn(['A']);
        $directory->method('isActive')->willReturn(true);
        $absence = $this->createStub(AbsenceLookup::class);
        $absence->method('active')->willReturnCallback(static fn ($company, $user): array => ['id' => $user, 'deputy_id' => $user === 'A' ? 'B' : 'A']);
        $db = $this->createStub(ConnectionInterface::class);
        $this->assertThrowsLegacyCode('OOO_CHAIN_CYCLE', static function () use ($directory, $absence, $db): void {
            (new ApproverResolver($directory, $absence))->prepare(static fn ($read) => $read($db), 'company', 'initiator', null,
                ApprovalSpec::parse(['approvers' => [['type' => 'department_head']]], static fn (): bool => false));
        });
    }

    private function assertThrowsLegacyCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected DomainProblem with legacy code {$expectedCode}.");
        } catch (DomainProblem $problem) {
            self::assertSame($expectedCode, $problem->legacyV1Code());
        }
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
