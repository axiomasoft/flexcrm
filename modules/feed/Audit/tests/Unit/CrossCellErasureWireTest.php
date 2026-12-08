<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\{WireClient, WireTransportInterface};
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\{InMemoryRingNonceStore, WireContext, WireHeaderConfig};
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

/**
 * @phpstan-type FilesReceiptData array{erasure_id: string, status?: string|int, purged_at?: string, code?: string, error_code?: string, held_artifacts?: list<object|int>|null}
 * @phpstan-type FilesHold array{node_id: string, hold_id: string, retain_until: string, legal_basis: string}
 */
final class CrossCellErasureWireTest extends TestCase
{
    public function testAuditOrchestratorUsesWireForMessengerAndIntraCellPortForFeed(): void
    {
        $jobId = Uuid::uuid7()->toString();
        $subjectId = Uuid::uuid7()->toString();
        $fixture = new F();
        $feedHeaders = new WireHeaderConfig('FlexCrm', 'feed', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central');
        $feedProtocol = new WireProtocol($feedHeaders, $fixture, static fn (): int => F::NOW);
        $msgProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'messenger', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'),
            $fixture,
            static fn (): int => F::NOW,
            nonceStore: new InMemoryRingNonceStore(),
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
        $feedHeaders = new WireHeaderConfig('FlexCrm', 'feed', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central');
        $feedProtocol = new WireProtocol($feedHeaders, $fixture, static fn (): int => F::NOW);
        $msgProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'messenger', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'),
            $fixture,
            static fn (): int => F::NOW,
            nonceStore: new InMemoryRingNonceStore(),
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

    /** @return iterable<string, array{FilesReceiptData, int, ?string, ?string, 4?: list<FilesHold>}> */
    public static function filesReceipts(): iterable
    {
        $base = ['erasure_id' => F::ROLE];
        $hold = ['node_id' => F::ACTOR, 'hold_id' => F::ROLE, 'retain_until' => '2030-01-01T00:00:00Z', 'legal_basis' => '402-ФЗ Art. 29'];
        $completed = ['status' => 'completed', 'purged_at' => '2030-01-01T00:00:00Z'];
        $problem = ['status' => 423, 'code' => 'legal_hold_active'];

        yield 'completed request' => [$base + $completed, 200, null, 'completed'];
        yield 'completed request without purge time' => [$base + ['status' => 'completed'], 200, null, null];
        yield 'completed request with invalid purge date' => [$base + ['status' => 'completed', 'purged_at' => '2030-02-31T00:00:00Z'], 200, null, null];
        yield 'completed request with fractional purge time' => [$base + ['status' => 'completed', 'purged_at' => '2030-01-01T04:30:00.123456789+04:30'], 200, null, 'completed'];
        yield 'accepted request' => [$base + ['status' => 'accepted'], 202, null, 'accepted'];
        yield 'request with no disposition' => [$base, 200, null, null];
        yield 'accepted request with no disposition' => [$base, 202, null, null];
        yield 'invalid operation ID' => [['erasure_id' => 'bad-id'] + $completed, 200, null, null];
        yield 'pending status' => [$base + ['status' => 'accepted'], 200, F::ROLE, 'accepted'];
        yield 'completed status' => [$base + ['status' => 'completed'], 200, F::ROLE, 'completed'];
        yield 'completed status for a different operation' => [$base + $completed, 200, F::ACTOR, null];
        yield 'poll response with no disposition' => [$base, 200, F::ROLE, null];
        yield 'held status' => [$base + ['status' => 'legally_held', 'held_artifacts' => [(object) $hold]], 200, F::ROLE, 'legally_held', [$hold]];
        yield 'legacy hold problem' => [$base + $problem + ['held_artifacts' => [(object) $hold]], 423, null, 'legally_held', [$hold]];
        yield 'hold problem' => [$base + ['status' => 423, 'error_code' => 'legal_hold_active', 'held_artifacts' => [(object) $hold]], 423, null, 'legally_held', [$hold]];
        yield 'conflicting hold codes' => [$base + ['status' => 423, 'error_code' => 'legal_hold_active', 'code' => 'other', 'held_artifacts' => [(object) $hold]], 423, null, null];
        yield 'empty hold problem' => [$base + $problem + ['held_artifacts' => []], 423, null, null];
        yield 'unverifiable hold details' => [$base + $problem + [
            'held_artifacts' => [(object) ['node_id' => F::ACTOR, 'legal_hold_id' => F::ROLE, 'hold_until' => null]],
        ], 423, null, null];
        yield 'null hold list' => [$base + $completed + ['held_artifacts' => null], 200, null, null];
        yield 'invalid hold item' => [$base + $completed + ['held_artifacts' => [42]], 200, null, null];
        yield 'conflicting completed data' => [$base + $completed + ['held_artifacts' => [(object) $hold]], 200, null, null];
    }

    /**
     * @param FilesReceiptData $data
     * @param list<FilesHold> $holds
     */
    #[DataProvider('filesReceipts')]
    public function testSignedFilesReceiptRequiresVerifiableDisposition(
        array $data, int $httpStatus, ?string $previous, ?string $expected, array $holds = [],
    ): void {
        $fixture = new F();
        $cells = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];
        $headers = new WireHeaderConfig('FlexCrm', 'feed', $cells, 'central');
        $client = new WireProtocol($headers, $fixture, static fn (): int => F::NOW);
        $server = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'files', $cells, 'central'), $fixture,
            static fn (): int => F::NOW, nonceStore: new InMemoryRingNonceStore(),
        );
        $operation = $previous === null
            ? new WireOperation('files.nodes.request_erasure', 'POST', '/internal/v1/files/nodes/request-erasure')
            : new WireOperation('files.nodes.get_erasure_status', 'GET', '/internal/v1/files/nodes/erasure/'.$previous, mutation: false);
        $wire = new ContractDouble(new DoubleServer(
            $server, $operation,
            static fn (): WireResult => $httpStatus === 423
                ? new WireResult(423, WireOutcome::NotApplied, problem: (object) $data)
                : WireResult::applied((object) $data, status: $httpStatus),
        ));
        $identity = WireContext::fromClaims(array_replace(F::claims(), ['issuer_cell' => 'feed', 'audience_cell' => 'files']), $headers);
        $participant = new WireErasureFiles(new WireClient($client, $wire, static fn (): array => []));
        if ($expected === null) {
            $this->expectException(DomainProblem::class);
            $this->expectExceptionMessage('Files erasure receipt is invalid.');
        }
        $receipt = $participant->reconcile($identity, [
            'id' => F::SCOPE, 'subject_id' => F::ACTOR, 'subject_type' => 'user',
            'cell_receipts_json' => $previous === null ? [] : ['files' => ['operation_id' => $previous, 'status' => 'accepted']],
        ]);
        self::assertSame(F::ROLE, $receipt->operationId);
        self::assertSame($expected, $receipt->status);
        self::assertEquals($holds, $receipt->holds);
    }

    public static function messengerReceipts(): iterable
    {
        yield 'running operation' => [['cell' => 'messenger', 'operation_id' => F::ROLE, 'status' => 'running', 'spaces_checked' => []], 202, 'accepted'];
        yield 'completed operation' => [['cell' => 'messenger', 'operation_id' => F::ROLE, 'status' => 'completed', 'spaces_checked' => ['chatom_msg']], 200, 'completed'];
        yield 'current handler, still running' => [['erasure_job_id' => F::ROLE, 'status' => 'running'], 200, 'accepted'];
        yield 'legacy receipt' => [['erasure_id' => F::ROLE, 'status' => 'completed'], 200, 'completed'];
        yield 'other job' => [['erasure_job_id' => F::ACTOR, 'status' => 'completed'], 200, null];
        yield 'missing disposition' => [['erasure_job_id' => F::ROLE], 200, null];
        yield 'failed' => [['erasure_job_id' => F::ROLE, 'status' => 'failed'], 200, null];
        yield 'invalid completion status code' => [['erasure_job_id' => F::ROLE, 'status' => 'completed'], 202, null];
        yield 'foreign cell receipt' => [['cell' => 'files', 'operation_id' => F::ROLE, 'status' => 'completed', 'spaces_checked' => []], 200, null];
        yield 'malformed space report' => [['cell' => 'messenger', 'operation_id' => F::ROLE, 'status' => 'completed', 'spaces_checked' => [42]], 200, null];
    }

    #[DataProvider('messengerReceipts')]
    public function testSignedMessengerReceiptReconcilesOnlyAnExplicitJobDisposition(array $data, int $httpStatus, ?string $expected): void
    {
        $fixture = new F();
        $cells = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];
        $headers = new WireHeaderConfig('FlexCrm', 'feed', $cells, 'central');
        $client = new WireProtocol($headers, $fixture, static fn (): int => F::NOW);
        $server = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'messenger', $cells, 'central'), $fixture,
            static fn (): int => F::NOW, nonceStore: new InMemoryRingNonceStore(),
        );
        $wire = new ContractDouble(new DoubleServer(
            $server,
            new WireOperation(WireErasureMessenger::PURGE_OPERATION, 'POST', WireErasureMessenger::PURGE_PATH),
            static fn (): WireResult => WireResult::applied((object) $data, status: $httpStatus),
        ));
        $identity = WireContext::fromClaims(array_replace(F::claims(), ['issuer_cell' => 'feed', 'audience_cell' => 'messenger']), $headers);
        $participant = new WireErasureMessenger(new WireClient($client, $wire, static fn (): array => []));
        if ($expected === null) {
            $this->expectException(DomainProblem::class);
            $this->expectExceptionMessage('Messenger erasure receipt is invalid.');
        }
        $receipt = $participant->reconcile($identity, [
            'id' => F::ROLE, 'subject_id' => F::ACTOR, 'subject_type' => 'user', 'erasure_mode' => 'full_purge',
        ]);
        self::assertSame(F::ROLE, $receipt->operationId);
        self::assertSame($expected, $receipt->status);
    }

    public function testWireErasureMessengerFinalizesDeferredAttachmentsWithHoldsAfterFilesTerminates(): void
    {
        $jobId = Uuid::uuid7()->toString();
        $subjectId = Uuid::uuid7()->toString();
        $hold = ['node_id' => F::ACTOR, 'hold_id' => F::ROLE, 'retain_until' => '2030-01-01T00:00:00Z', 'legal_basis' => '402-ФЗ Art. 29'];
        $fixture = new F();
        $feedHeaders = new WireHeaderConfig('FlexCrm', 'feed', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central');
        $feedProtocol = new WireProtocol($feedHeaders, $fixture, static fn (): int => F::NOW);
        $msgProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'messenger', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'),
            $fixture,
            static fn (): int => F::NOW,
            nonceStore: new InMemoryRingNonceStore(),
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
        $job['held_artifacts'] = [array_replace($hold, ['node_id' => F::ROLE])];
        try {
            $messenger->reconcile($identity, $job);
            self::fail('Conflicting custody records must stop the continuation.');
        } catch (DomainProblem $error) {
            self::assertSame('audit.files_erasure_invalid_receipt', $error->errorCode);
            self::assertCount(1, $seenCalls);
        }
        unset($job['held_artifacts']);

        $finalized = $messenger->reconcile($identity, $job);
        self::assertSame('completed', $finalized->status);
        self::assertCount(2, $seenCalls);
        self::assertSame($jobId, $seenCalls[0]['idempotency_key']);
        self::assertFalse($seenCalls[0]['files_terminal']);
        self::assertSame([], $seenCalls[0]['held_artifacts']);
        self::assertSame($jobId.':attachments', $seenCalls[1]['idempotency_key']);
        self::assertTrue($seenCalls[1]['files_terminal']);
        self::assertEquals([(object) $hold], $seenCalls[1]['held_artifacts']);
    }
}
