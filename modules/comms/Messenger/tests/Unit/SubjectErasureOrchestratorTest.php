<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode};
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Testing\{ContractDouble, DoubleServer, FaultMode};
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\{WireOperation, WireResult};
use FlexCrm\Modules\Messenger\Application\Erasure\ErasureCellReceipt;
use FlexCrm\Modules\Messenger\Application\Erasure\Ports\{ErasureJobs, ErasureParticipants, FinalizeErasure};
use FlexCrm\Modules\Messenger\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\WireKnowKitSubjectPurge;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

final class SubjectErasureOrchestratorTest extends TestCase
{
    private const string JOB = '0194f3a3-0000-7000-8000-000000000311';

    public function testMissingSpaceStopsBeforeAnyDestructivePhase(): void
    {
        $state = ['id' => self::JOB, 'phase' => 1, 'status' => 'preflight'];
        $participants = $this->createMock(ErasureParticipants::class);
        $participants->method('preflight')->willReturn(['chatom_msg_space_state', 'chatom_ent_space_state']);
        foreach (['terminateSessions', 'files', 'content', 'derived', 'knowKit'] as $method) {
            $participants->expects($this->never())->method($method);
        }
        $finalize = $this->createMock(FinalizeErasure::class);
        $finalize->expects($this->never())->method('complete');
        $worker = new SubjectErasureOrchestrator($this->jobs($state), $participants, $finalize);
        try {
            $worker->advance($this->scope(), self::JOB);
            self::fail('An incomplete space inventory passed preflight.');
        } catch (MessengerProblem $e) {
            self::assertSame(503, $e->status);
            self::assertSame('preflight_failed', $e->problemCode);
        }
        self::assertSame(['id' => self::JOB, 'phase' => 1, 'status' => 'preflight_failed'], $state);
    }

    public function testKnowKitOutageResumesAndAcceptedFileWithholdsTerminalReceipt(): void
    {
        $fixture = new F();
        $identity = $fixture->context(['issuer_cell' => 'comms', 'audience_cell' => 'ai']);
        $operation = new WireOperation(WireKnowKitSubjectPurge::OPERATION, 'POST', WireKnowKitSubjectPurge::PATH);
        $catalog = json_decode(file_get_contents(dirname(__DIR__, 5).'/contracts/comms/wire.json'), flags: JSON_THROW_ON_ERROR);
        $contract = array_values(array_filter($catalog->operations, fn (object $op): bool => $op->name === $operation->name))[0];
        $transport = new ContractDouble(new DoubleServer($fixture->protocol('ai'), $operation,
            static function (WireCall $call) use ($contract): WireResult {
                $validator = new Validator();
                self::assertTrue($validator->validate($call->payload(), $contract->request)->isValid());
                $data = (object) ['erasure_op_id' => F::OPERATION_ID, 'status' => 'completed',
                    'purged_chunk_count' => 1, 'purged_pii_rows' => 1];
                self::assertTrue($validator->validate($data, $contract->responses->{'200'})->isValid());

                return WireResult::applied($data);
            },
        ), FaultMode::Unavailable);
        $client = new WireKnowKitSubjectPurge(new WireClient($fixture->protocol('comms'), $transport, static fn (): array => []));
        $state = ['id' => self::JOB, 'phase' => 1, 'status' => 'preflight', 'cell_receipts_json' => [], 'checkpoint' => []];
        $participants = $this->createMock(ErasureParticipants::class);
        $participants->method('preflight')->willReturn(SubjectErasureOrchestrator::REQUIRED_SPACES);
        $participants->expects($this->once())->method('terminateSessions');
        $participants->expects($this->once())->method('content')->with($this->anything(), $this->anything(), 500)->willReturn(null);
        $participants->expects($this->once())->method('derived')->with($this->anything(), $this->anything(), 500)->willReturn(null);
        $participants->expects($this->exactly(2))->method('knowKit')->willReturnCallback(
            fn () => $client->purge($identity, F::OPERATION_ID, self::JOB, str_repeat('a', 64), ['comms:message:'.F::ACTOR]),
        );
        $hold = ['node_id' => F::ACTOR, 'hold_id' => F::ROLE, 'retain_until' => '2030-01-01T00:00:00Z', 'legal_basis' => '402-ФЗ Art. 29'];
        $participants->expects($this->exactly(3))->method('files')->willReturnOnConsecutiveCalls(
            new ErasureCellReceipt(F::COMPANY, 'accepted'),
            new ErasureCellReceipt(F::COMPANY, 'accepted'),
            new ErasureCellReceipt(F::COMPANY, 'legally_held', [$hold]),
        );
        $finalize = $this->createMock(FinalizeErasure::class);
        $finalize->expects($this->once())->method('complete')->willReturnCallback(static function ($scope, array $job) use ($hold): array {
            self::assertSame([$hold], $job['held_artifacts']);
            self::assertSame('completed', $job['cell_receipts_json']['ai']['status']);
            self::assertSame('legally_held', $job['cell_receipts_json']['files']['status']);

            return array_replace($job, ['status' => 'completed_with_legal_holds']);
        });
        $orchestrator = new SubjectErasureOrchestrator($this->jobs($state), $participants, $finalize);
        $scope = $this->scope();
        for ($i = 0; $i < 5; ++$i) {
            $orchestrator->advance($scope, self::JOB);
        }
        try {
            $orchestrator->advance($scope, self::JOB);
            self::fail('Unavailable KnowKit passed Phase 5.');
        } catch (MessengerProblem $e) {
            self::assertSame(503, $e->status);
        }
        self::assertSame(5, $state['phase']);
        self::assertSame(['derived_completed' => true], $state['checkpoint']);
        $transport->fault = null;
        self::assertSame('awaiting_cell_completion', $orchestrator->advance($scope, self::JOB)['status']);
        self::assertSame('accepted', $orchestrator->advance($scope, self::JOB)['cell_receipts_json']['files']['status']);
        self::assertSame('legally_held', $orchestrator->advance($scope, self::JOB)['cell_receipts_json']['files']['status']);
        self::assertSame('completed_with_legal_holds', $orchestrator->advance($scope, self::JOB)['status']);
    }

    private function jobs(array &$state): ErasureJobs
    {
        $store = $this->createStub(ErasureJobs::class);
        $store->method('claim')->willReturnCallback(static function () use (&$state): array {
            return $state;
        });
        $store->method('checkpoint')->willReturnCallback(static function ($scope, $id, $lease, array $changes) use (&$state): array {
            return $state = array_replace($state, $changes);
        });

        return $store;
    }

    private function scope(): ScopeContext
    {
        return new ScopeContext('flexcrm', F::ACCOUNT, F::INCARNATION, F::COMPANY, ScopeMode::Scoped, [F::COMPANY],
            F::ACTOR, F::ROLE, SchemaSearchPath::from(['comms']));
    }
}
