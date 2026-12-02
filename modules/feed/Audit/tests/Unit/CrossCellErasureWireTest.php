<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Unit;

use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\{WireClient, WireTransportInterface};
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\{WireContext, WireHeaderConfig};
use FlexChassis\Wire\Testing\{ContractDouble, DoubleServer};
use FlexChassis\Wire\Tests\Support\WireFixture as F;
use FlexChassis\Wire\{WireOperation, WireOutcome, WireProtocol, WireRequest, WireResponse, WireResult};
use FlexCrm\Modules\Audit\Application\Erasure\ErasureCellReceipt;
use FlexCrm\Modules\Audit\Application\Erasure\Ports\{ErasureJobs, FinalizeErasure};
use FlexCrm\Modules\Audit\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Audit\Infrastructure\Erasure\{CommsErasureParticipants, WireErasureFiles, WireErasureMessenger, WireKnowKitSubjectPurge};
use FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories\PgErasureInventory;
use FlexCrm\Modules\Feed\Domain\Contracts\FeedSubjectErasure;
use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

final class CrossCellErasureWireTest extends TestCase
{
    public function testAuditOrchestratorUsesWireForMessengerAndIntraCellPortForFeed(): void
    {
        $jobId = Uuid::uuid7()->toString();
        $subjectId = Uuid::uuid7()->toString();
        $fixture = new F();
        $feedHeaders = new WireHeaderConfig('FlexCrm', 'feed', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
        $feedProtocol = new WireProtocol($feedHeaders, $fixture, static fn (): int => F::NOW);
        $msgProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'messenger', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'),
            $fixture,
            static fn (): int => F::NOW,
        );
        $identity = WireContext::fromClaims(
            array_replace(F::claims(), ['issuer_cell' => 'feed', 'audience_cell' => 'messenger']),
            $feedHeaders,
        );

        $wireCalled = false;
        $double = new ContractDouble(new DoubleServer(
            $msgProtocol,
            new WireOperation(WireErasureMessenger::PURGE_OPERATION, 'POST', WireErasureMessenger::PURGE_PATH),
            static function (WireCall $call) use ($jobId, $subjectId, &$wireCalled): WireResult {
                $wireCalled = true;
                self::assertSame($jobId, $call->payload()->erasure_job_id);
                self::assertSame($subjectId, $call->payload()->subject_id);

                return WireResult::applied((object) ['erasure_job_id' => $jobId, 'status' => 'completed', 'redacted_count' => 3]);
            },
        ));

        $feedPurged = false;
        $feedErasure = $this->createMock(FeedSubjectErasure::class);
        $feedErasure->expects(self::once())->method('purgeBatch')->willReturnCallback(
            static function (ScopeContext $s, string $j, string $subj) use ($jobId, $subjectId, &$feedPurged): ?array {
                self::assertSame($jobId, $j);
                self::assertSame($subjectId, $subj);
                $feedPurged = true;

                return null;
            },
        );

        $db = $this->createStub(Connection::class);
        $db->method('transactionLevel')->willReturn(0);
        $secrets = new FileSecrets(sys_get_temp_dir());

        $wireClient = new WireClient($feedProtocol, $double, static fn (): array => []);
        $participants = new CommsErasureParticipants(
            new PgErasureInventory($db, $feedErasure),
            $feedErasure,
            new WireErasureMessenger($wireClient),
            new WireErasureFiles($wireClient),
            new WireKnowKitSubjectPurge($wireClient),
            $secrets,
            static fn (): WireContext => $identity,
            static function (): void {},
        );

        $state = [
            'id' => $jobId,
            'subject_id' => $subjectId,
            'subject_type' => 'user',
            'erasure_mode' => 'anonymize_business_context',
            'phase' => 2,
            'status' => 'running',
            'cell_receipts_json' => [],
            'held_artifacts' => [],
            'checkpoint' => [],
        ];
        $jobs = $this->createStub(ErasureJobs::class);
        $jobs->method('claim')->willReturnCallback(static function ($s, $id, $lease) use (&$state): array {
            return $state + ['lease_token' => $lease];
        });
        $jobs->method('checkpoint')->willReturnCallback(static function ($s, $id, $lease, array $changes) use (&$state): array {
            return $state = array_replace($state, $changes);
        });

        $orchestrator = new SubjectErasureOrchestrator($jobs, $participants, $this->createStub(FinalizeErasure::class));
        $scope = new ScopeContext('flexcrm', F::ACCOUNT, F::INCARNATION, F::SCOPE, ScopeMode::System, [], F::ACTOR, null,
            SchemaSearchPath::from(['feed', 'audit']), scopeGucNoun: 'company', binding: new TenantBindingExpectation('res', F::INCARNATION, '1'));

        // Phase 2 -> WireErasureMessenger -> phase 3
        $orchestrator->advance($scope, $jobId);
        self::assertTrue($wireCalled);
        self::assertSame(3, $state['phase']);
        self::assertSame('completed', $state['cell_receipts_json']['messenger']['status']);

        // Phase 4 -> FeedSubjectErasure -> phase 5
        $state['phase'] = 4;
        $orchestrator->advance($scope, $jobId);
        self::assertTrue($feedPurged);
        self::assertSame(5, $state['phase']);
    }

    public function testWireErasureMessengerPollsAcceptedOperationIdUntilCompleted(): void
    {
        $jobId = Uuid::uuid7()->toString();
        $subjectId = Uuid::uuid7()->toString();
        $fixture = new F();
        $feedHeaders = new WireHeaderConfig('FlexCrm', 'feed', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
        $feedProtocol = new WireProtocol($feedHeaders, $fixture, static fn (): int => F::NOW);
        $msgProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'messenger', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'),
            $fixture,
            static fn (): int => F::NOW,
        );
        $identity = WireContext::fromClaims(
            array_replace(F::claims(), ['issuer_cell' => 'feed', 'audience_cell' => 'messenger']),
            $feedHeaders,
        );

        $purgeCalls = 0;
        $statusCalls = 0;
        $purgeServer = new DoubleServer(
            $msgProtocol,
            new WireOperation(WireErasureMessenger::PURGE_OPERATION, 'POST', WireErasureMessenger::PURGE_PATH),
            static function (WireCall $call) use ($jobId, &$purgeCalls): WireResult {
                ++$purgeCalls;
                self::assertSame($jobId, $call->payload()->erasure_job_id);

                return WireResult::applied((object) [
                    'erasure_job_id' => $jobId,
                    'status' => 'accepted',
                ], status: 202);
            },
        );
        $statusServer = new DoubleServer(
            $msgProtocol,
            new WireOperation(WireErasureMessenger::STATUS_OPERATION, 'GET', WireErasureMessenger::STATUS_PATH_PREFIX.$jobId, mutation: false),
            static function (WireCall $call) use ($jobId, &$statusCalls): WireResult {
                ++$statusCalls;

                return WireResult::applied((object) [
                    'erasure_job_id' => $jobId,
                    'status' => 'completed',
                    'redacted_count' => 5,
                ]);
            },
        );
        $double = new class($purgeServer, $statusServer) implements WireTransportInterface {
            public function __construct(private DoubleServer $purge, private DoubleServer $status) {}

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                return $request->path === WireErasureMessenger::PURGE_PATH
                    ? $this->purge->receive($request)
                    : $this->status->receive($request);
            }
        };

        $wireClient = new WireClient($feedProtocol, $double, static fn (): array => []);
        $messenger = new WireErasureMessenger($wireClient);
        $job = [
            'id' => $jobId,
            'subject_id' => $subjectId,
            'subject_type' => 'user',
            'erasure_mode' => 'anonymize_business_context',
            'held_artifacts' => [],
            'cell_receipts_json' => [],
        ];

        $accepted = $messenger->reconcile($identity, $job);
        self::assertSame($jobId, $accepted->operationId);
        self::assertSame('accepted', $accepted->status);
        self::assertSame(1, $purgeCalls);

        $job['cell_receipts_json']['messenger'] = [
            'operation_id' => $accepted->operationId,
            'status' => $accepted->status,
        ];
        $completed = $messenger->reconcile($identity, $job);
        self::assertSame($jobId, $completed->operationId);
        self::assertSame('completed', $completed->status);
        self::assertSame(1, $purgeCalls);
        self::assertSame(1, $statusCalls);
    }

    public function testWireErasureMessengerFinalizesDeferredAttachmentsWithHoldsAfterFilesTerminates(): void
    {
        $jobId = Uuid::uuid7()->toString();
        $subjectId = Uuid::uuid7()->toString();
        $hold = ['node_id' => F::ACTOR, 'hold_id' => F::ROLE, 'retain_until' => '2030-01-01T00:00:00Z', 'legal_basis' => '402-ФЗ Art. 29'];
        $fixture = new F();
        $feedHeaders = new WireHeaderConfig('FlexCrm', 'feed', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
        $feedProtocol = new WireProtocol($feedHeaders, $fixture, static fn (): int => F::NOW);
        $msgProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'messenger', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'),
            $fixture,
            static fn (): int => F::NOW,
        );
        $identity = WireContext::fromClaims(
            array_replace(F::claims(), ['issuer_cell' => 'feed', 'audience_cell' => 'messenger']),
            $feedHeaders,
        );

        $seenCalls = [];
        $double = new ContractDouble(new DoubleServer(
            $msgProtocol,
            new WireOperation(WireErasureMessenger::PURGE_OPERATION, 'POST', WireErasureMessenger::PURGE_PATH),
            static function (WireCall $call) use ($jobId, &$seenCalls): WireResult {
                $payload = $call->payload();
                $seenCalls[] = [
                    'idempotency_key' => $call->idempotencyKey,
                    'files_terminal' => $payload->files_terminal ?? null,
                    'held_artifacts' => $payload->held_artifacts ?? [],
                ];

                return ($payload->files_terminal ?? false) === true
                    ? WireResult::applied((object) ['erasure_job_id' => $jobId, 'status' => 'completed', 'redacted_count' => 7], status: 200)
                    : WireResult::applied((object) ['erasure_job_id' => $jobId, 'status' => 'accepted', 'redacted_count' => 5], status: 202);
            },
        ));

        $messenger = new WireErasureMessenger(new WireClient($feedProtocol, $double, static fn (): array => []));
        $job = [
            'id' => $jobId,
            'subject_id' => $subjectId,
            'subject_type' => 'user',
            'erasure_mode' => 'anonymize_business_context',
            'held_artifacts' => [],
            'cell_receipts_json' => [],
        ];

        $deferred = $messenger->reconcile($identity, $job);
        self::assertSame('accepted', $deferred->status);

        $job['cell_receipts_json']['messenger'] = ['operation_id' => $deferred->operationId, 'status' => 'accepted'];
        $job['cell_receipts_json']['files'] = ['operation_id' => F::SCOPE, 'status' => 'legally_held', 'holds' => [$hold]];
        $job['held_artifacts'] = [$hold];

        $finalized = $messenger->reconcile($identity, $job);
        self::assertSame('completed', $finalized->status);
        self::assertCount(2, $seenCalls);
        self::assertSame($jobId, $seenCalls[0]['idempotency_key']);
        self::assertFalse($seenCalls[0]['files_terminal']);
        self::assertSame([], $seenCalls[0]['held_artifacts']);
        self::assertSame($jobId.':attachments', $seenCalls[1]['idempotency_key']);
        self::assertTrue($seenCalls[1]['files_terminal']);
        self::assertCount(1, $seenCalls[1]['held_artifacts']);
    }
}
