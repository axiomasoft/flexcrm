<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Unit;

use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode};
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\{WireContext, WireHeaderConfig};
use FlexChassis\Wire\Testing\{ContractDouble, DoubleServer, FaultMode};
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\{WireOperation, WireProtocol, WireResult};
use FlexCrm\Modules\Audit\Application\Erasure\ErasureCellReceipt;
use FlexCrm\Modules\Audit\Application\Erasure\Ports\{ErasureJobs, ErasureParticipants, FinalizeErasure};
use FlexCrm\Modules\Audit\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Audit\Domain\AuditProblem;
use FlexCrm\Modules\Audit\Infrastructure\Erasure\WireKnowKitSubjectPurge;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

final class SubjectErasureOrchestratorTest extends TestCase
{
    private const string JOB = '0194f3a3-0000-7000-8000-000000000311';

    public function testMissingLocalDomainStopsBeforeAnyDestructivePhase(): void
    {
        $state = ['id' => self::JOB, 'phase' => 1, 'status' => 'preflight'];
        $participants = $this->createMock(ErasureParticipants::class);
        $participants->method('preflight')->willReturn(['audit']);
        foreach (['messenger', 'files', 'feed', 'knowKit'] as $method) {
            $participants->expects($this->never())->method($method);
        }
        $finalize = $this->createMock(FinalizeErasure::class);
        $finalize->expects($this->never())->method('complete');
        $worker = new SubjectErasureOrchestrator($this->jobs($state), $participants, $finalize);
        try {
            $worker->advance($this->scope(), self::JOB);
            self::fail('An incomplete local inventory passed preflight.');
        } catch (AuditProblem $e) {
            self::assertSame(503, $e->status);
            self::assertSame('preflight_failed', $e->problemCode);
        }
        self::assertSame(['id' => self::JOB, 'phase' => 1, 'status' => 'preflight_failed', 'retry_seconds' => 60], $state);
    }

    public function testKnowKitOutageResumesAndAcceptedFileWithholdsTerminalReceipt(): void
    {
        $fixture = new F();
        $feedHeaders = new WireHeaderConfig('FlexCrm', 'feed', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
        $aiProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'ai', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'),
            $fixture,
            static fn (): int => F::NOW,
        );
        $feedProtocol = new WireProtocol($feedHeaders, $fixture, static fn (): int => F::NOW);
        $identity = WireContext::fromClaims(
            array_replace(F::claims(), ['issuer_cell' => 'feed', 'audience_cell' => 'ai']),
            $feedHeaders,
        );
        $operation = new WireOperation(WireKnowKitSubjectPurge::OPERATION, 'POST', WireKnowKitSubjectPurge::PATH);
        $wirePath = is_file(dirname(__DIR__, 5).'/contracts/feed/wire.json')
            ? dirname(__DIR__, 5).'/contracts/feed/wire.json'
            : dirname(__DIR__, 5).'/contracts/comms/wire.json';
        $catalog = json_decode(file_get_contents($wirePath), flags: JSON_THROW_ON_ERROR);
        $contract = array_values(array_filter($catalog->operations, fn (object $op): bool => $op->name === $operation->name))[0];
        $transport = new ContractDouble(new DoubleServer($aiProtocol, $operation,
            static function (WireCall $call) use ($contract): WireResult {
                $validator = new Validator();
                self::assertTrue($validator->validate($call->payload(), $contract->request)->isValid());
                $data = (object) ['erasure_op_id' => F::OPERATION_ID, 'status' => 'completed',
                    'purged_chunk_count' => 1, 'purged_pii_rows' => 1];
                self::assertTrue($validator->validate($data, $contract->responses->{'200'})->isValid());

                return WireResult::applied($data);
            },
        ), FaultMode::Unavailable);
        $client = new WireKnowKitSubjectPurge(new WireClient($feedProtocol, $transport, static fn (): array => []));
        $state = ['id' => self::JOB, 'phase' => 1, 'status' => 'preflight', 'cell_receipts_json' => [], 'checkpoint' => []];
        $participants = $this->createMock(ErasureParticipants::class);
        $participants->method('preflight')->willReturn(SubjectErasureOrchestrator::REQUIRED_SPACES);
        $participants->expects($this->once())->method('messenger')->willReturn(
            new ErasureCellReceipt(self::JOB, 'completed'),
        );
        $participants->expects($this->once())->method('feed')->with($this->anything(), $this->anything(), 500)->willReturn(null);
        $participants->expects($this->exactly(2))->method('knowKit')->willReturnCallback(
            fn () => $client->purge($identity, F::OPERATION_ID, self::JOB, str_repeat('a', 64), ['comms:message:'.F::ACTOR]),
        );
        $hold = ['node_id' => F::ACTOR, 'hold_id' => F::ROLE, 'retain_until' => '2030-01-01T00:00:00Z', 'legal_basis' => '402-ФЗ Art. 29'];
        $participants->expects($this->exactly(3))->method('files')->willReturnOnConsecutiveCalls(
            new ErasureCellReceipt(F::SCOPE, 'accepted'),
            new ErasureCellReceipt(F::SCOPE, 'accepted'),
            new ErasureCellReceipt(F::SCOPE, 'legally_held', [$hold]),
        );
        $finalize = $this->createMock(FinalizeErasure::class);
        $finalize->expects($this->once())->method('complete')->willReturnCallback(static function ($scope, array $job) use ($hold): array {
            self::assertSame([$hold], $job['held_artifacts']);
            self::assertSame('completed', $job['cell_receipts_json']['messenger']['status']);
            self::assertSame('completed', $job['cell_receipts_json']['ai']['status']);
            self::assertSame('legally_held', $job['cell_receipts_json']['files']['status']);

            return array_replace($job, ['status' => 'completed_with_legal_holds']);
        });
        $orchestrator = new SubjectErasureOrchestrator($this->jobs($state), $participants, $finalize);
        $scope = $this->scope();
        for ($i = 0; $i < 6; ++$i) {
            $orchestrator->advance($scope, self::JOB);
        }
        try {
            $orchestrator->advance($scope, self::JOB);
            self::fail('Unavailable KnowKit passed Phase 5.');
        } catch (AuditProblem $e) {
            self::assertSame(503, $e->status);
        }
        self::assertSame(5, $state['phase']);
        $transport->fault = null;
        self::assertSame('awaiting_cell_completion', $orchestrator->advance($scope, self::JOB)['status']);
        self::assertSame('completed_with_legal_holds', $orchestrator->advance($scope, self::JOB)['status']);
    }

    public function testAlreadyPersistedJobPastPhaseTwoRecoversMissingMessengerReceiptBeforeFinalizing(): void
    {
        $state = [
            'id' => self::JOB,
            'phase' => 6,
            'status' => 'awaiting_cell_completion',
            'held_artifacts' => [],
            'cell_receipts_json' => [
                'files' => ['operation_id' => F::SCOPE, 'status' => 'completed', 'holds' => []],
                'ai' => ['operation_id' => F::OPERATION_ID, 'status' => 'completed', 'holds' => []],
            ],
            'checkpoint' => [],
        ];
        $participants = $this->createMock(ErasureParticipants::class);
        $participants->expects($this->once())->method('messenger')
            ->willReturn(new ErasureCellReceipt(self::JOB, 'completed'));
        $finalize = $this->createMock(FinalizeErasure::class);
        $finalize->expects($this->once())->method('complete')
            ->willReturnCallback(static fn ($scope, array $job): array => array_replace($job, ['status' => 'completed']));

        $orchestrator = new SubjectErasureOrchestrator($this->jobs($state), $participants, $finalize);
        $scope = $this->scope();

        $recovered = $orchestrator->advance($scope, self::JOB);
        self::assertSame('completed', $recovered['cell_receipts_json']['messenger']['status']);
        self::assertSame('completed', $orchestrator->advance($scope, self::JOB)['status']);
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
        return new ScopeContext('flexcrm', F::ACCOUNT, F::INCARNATION, F::SCOPE, ScopeMode::Scoped, [F::SCOPE],
            F::ACTOR, F::ROLE, SchemaSearchPath::from(['feed', 'audit']));
    }
}
