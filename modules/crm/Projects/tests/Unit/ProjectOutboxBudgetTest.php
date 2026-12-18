<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Projects\Application\Services\ProjectProvisioningOrchestrator;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectWorkspaceProvisioner;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;
use FlexCrm\Modules\Projects\Infrastructure\Wire\WireDriveProvisioningClient;
use FlexCrm\Modules\Projects\Infrastructure\Wire\WireFeedProvisioningClient;
use FlexCrm\Modules\Projects\Infrastructure\Wire\WireMessengerProvisioningClient;
use Generator;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProjectOutboxBudgetTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-1111-7000-8000-000000000001';

    private const string COMPANY_ID = '0194f3a0-2222-7000-8000-000000000002';

    private const string ACTOR_ID = '0194f3a0-3333-7000-8000-000000000003';

    private const string PROJECT_ID = '0194f3a0-4444-7000-8000-000000000004';

    private const string OPERATION_ID = '0194f3a0-5555-7000-8000-000000000005';

    public function test_wire_clients_abort_when_deadline_below_201ms(): void
    {
        /** @var list<WireRequest> $sentRequests */
        $sentRequests = [];
        $wireClient = $this->createSignedWireClient($sentRequests);

        $headers = new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm', 'messenger', 'feed', 'files', 'ai'], 'central');
        $context = static fn (string $account, string $company, string $actor, string $cell) =>
            WireContext::fromClaims(array_replace(WireFixture::claims(), [
                'issuer_cell' => 'crm', 'audience_cell' => $cell, 'account_id' => $account,
                'scope_id' => $company, 'actor_id' => $actor, 'issued_at_unix_ms' => (int) (microtime(true) * 1000),
                'nonce' => bin2hex(random_bytes(16)),
            ]), $headers);
        $driveClient = new WireDriveProvisioningClient($wireClient, contextFactory: $context);
        $messengerClient = new WireMessengerProvisioningClient($wireClient, contextFactory: $context);
        $feedClient = new WireFeedProvisioningClient($wireClient, contextFactory: $context);
        $project = $this->makeProject();

        $fixedNowNs = 1_000_000_000_000;
        $clock = static fn (): int => $fixedNowNs;

        // Every budget strictly < 201ms (including 200ms, 150ms, 30ms, 0ms — proving zero clamp(30, 150)!) MUST abort before sending!
        foreach ([200, 150, 30, 0] as $insufficientMs) {
            $lowBudget = WireDeadlineBudget::start($insufficientMs, $clock, $fixedNowNs);

            foreach ([
                static fn () => $driveClient->ensureEntityDrive($project, self::ACCOUNT_ID, self::ACTOR_ID, self::OPERATION_ID, 'idem-drive', $lowBudget),
                static fn () => $messengerClient->ensureProjectSpace($project, self::ACCOUNT_ID, self::ACTOR_ID, self::OPERATION_ID, 'idem-chat', $lowBudget),
                static fn () => $feedClient->ensureProjectFeedGroup($project, self::ACCOUNT_ID, self::ACTOR_ID, self::OPERATION_ID, 'idem-feed', $lowBudget),
            ] as $call) {
                try {
                    $ignored = $call();
                    unset($ignored);
                    self::fail(sprintf('Expected Wire client to abort at %dms budget (< 201ms).', $insufficientMs));
                } catch (DomainProblem $problem) {
                    self::assertSame('projects.wire_deadline_budget_insufficient', $problem->errorCode);
                    self::assertSame(504, $problem->httpStatus());
                }
            }
        }

        self::assertCount(0, $sentRequests, 'Zero HTTP/Wire requests may be sent when deadline budget < 201ms.');

        // With >= 201ms budget (e.g. 450ms), all 3 Wire calls succeed with canonical `FlexCrm-*` headers (no `X-`)
        $sufficientBudget = WireDeadlineBudget::start(450, $clock, $fixedNowNs);
        $driveRes = $driveClient->ensureEntityDrive($project, self::ACCOUNT_ID, self::ACTOR_ID, self::OPERATION_ID, 'idem-drive-ok', $sufficientBudget, ['Документы']);
        $chatRes = $messengerClient->ensureProjectSpace($project, self::ACCOUNT_ID, self::ACTOR_ID, self::OPERATION_ID, 'idem-chat-ok', $sufficientBudget, [self::ACTOR_ID]);
        $feedRes = $feedClient->ensureProjectFeedGroup($project, self::ACCOUNT_ID, self::ACTOR_ID, self::OPERATION_ID, 'idem-feed-ok', $sufficientBudget, [self::ACTOR_ID]);

        self::assertSame($project->driveId, $driveRes['drive_id']);
        self::assertSame($project->chatSpaceId, $chatRes['space_id']);
        self::assertSame($project->feedGroupId, $feedRes['group_id']);
        self::assertCount(3, $sentRequests);

        foreach ($sentRequests as $req) {
            self::assertNotNull($req->header('FlexCrm-Context'));
            self::assertNotNull($req->header('FlexCrm-Signature'));
            self::assertNotNull($req->header('FlexCrm-Deadline-Remaining-Ms'));
            // 450ms - 50ms hop overhead = 400ms (never clamped to 150ms!)
            self::assertSame('400', $req->header('FlexCrm-Deadline-Remaining-Ms'));
        }
    }

    public function test_wire_client_aborts_inside_open_database_transaction_s04(): void
    {
        /** @var list<WireRequest> $sentRequests */
        $sentRequests = [];
        $wireClient = $this->createSignedWireClient($sentRequests);
        $openTxConn = $this->createConnectionWithTxDepth(1);
        $driveClient = new WireDriveProvisioningClient($wireClient, $openTxConn);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('S04 violation');

        $ignored = $driveClient->ensureEntityDrive(
            $this->makeProject(),
            self::ACCOUNT_ID,
            self::ACTOR_ID,
            self::OPERATION_ID,
            'idem-tx',
            WireDeadlineBudget::start(1000),
        );
        unset($ignored);
    }

    public function test_orchestrator_rejects_budget_below_201ms_and_returns_receipts_without_marking_ready(): void
    {
        $markedState = null;
        $repo = new class($markedState) implements ProjectRepository {
            public function __construct(private ?string &$stateRef) {}

            public function createWithOutbox(Project $project, ProjectMember $ownerMember, string $accountId, string $operationId, string $idempotencyKey, array $outboxPayload, ?string $traceparent = null): Project
            {
                return $project;
            }

            public function findById(string $projectId): ?Project
            {
                return null;
            }

            public function listVisible(?string $status = null, ?string $kind = null, int $limit = 50, ?string $afterId = null, array $companyIds = []): array
            {
                return [];
            }

            public function updateWithOutbox(Project $updated, int $expectedVersion, string $accountId, string $operationId, string $idempotencyKey, string $eventType, array $outboxPayload, ?string $traceparent = null): Project
            {
                return $updated;
            }

            public function bumpAclEpochWithOutbox(string $projectId, string $accountId, string $operationId, string $idempotencyKey, string $eventType, callable $payloadBuilder, ?string $traceparent = null, ?callable $inTxMutation = null): Project
            {
                throw new RuntimeException('Unused');
            }

            public function markProvisioningState(string $projectId, string $provisioningState): void
            {
                $this->stateRef = $provisioningState;
            }
        };

        $calls = 0;
        $provisioner = new class($calls) implements ProjectWorkspaceProvisioner {
            public function __construct(private int &$callsRef) {}

            public function ensureEntityDrive(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $seedFolders = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                ++$this->callsRef;

                return ['drive_id' => $project->driveId, 'root_node_id' => '0194f3a0-6666-7000-8000-000000000006'];
            }

            public function ensureProjectSpace(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $memberUserIds = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                ++$this->callsRef;

                return ['space_id' => $project->chatSpaceId, 'created' => true];
            }

            public function ensureProjectFeedGroup(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $initialMemberIds = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                ++$this->callsRef;

                return ['group_id' => $project->feedGroupId, 'created' => true];
            }
        };

        $orchestrator = new ProjectProvisioningOrchestrator($provisioner, $repo);
        $project = $this->makeProject();

        try {
            $ignored = $orchestrator->provisionWorkspace($project, self::ACCOUNT_ID, self::ACTOR_ID, self::OPERATION_ID, 'idem', 200);
            unset($ignored);
            self::fail('Expected orchestrator to reject 200ms budget.');
        } catch (DomainProblem $e) {
            self::assertSame('projects.wire_deadline_budget_insufficient', $e->errorCode);
        }
        self::assertSame(0, $calls);
        self::assertNull($markedState);

        $res = $orchestrator->provisionWorkspace($project, self::ACCOUNT_ID, self::ACTOR_ID, self::OPERATION_ID, 'idem', 500);
        self::assertSame(3, $calls);
        self::assertNull($markedState);
        self::assertSame(['project_id', 'drive', 'chat', 'feed'], array_keys($res));
        self::assertSame($project->id, $res['project_id']);
        self::assertSame($project->driveId, $res['drive']['drive_id']);
        self::assertNotSame($project->driveId, $res['drive']['root_node_id']);
        self::assertSame($project->chatSpaceId, $res['chat']['space_id']);
        self::assertSame($project->feedGroupId, $res['feed']['group_id']);
    }

    public function test_orchestrator_enforces_monotonic_budget_across_sequential_wire_calls(): void
    {
        $nowNs = 1_000_000_000_000;
        $clock = static function () use (&$nowNs): int {
            return $nowNs;
        };

        $markedState = null;
        $repo = new class($markedState) implements ProjectRepository {
            public function __construct(private ?string &$stateRef) {}

            public function createWithOutbox(Project $project, ProjectMember $ownerMember, string $accountId, string $operationId, string $idempotencyKey, array $outboxPayload, ?string $traceparent = null): Project
            {
                return $project;
            }

            public function findById(string $projectId): ?Project
            {
                return null;
            }

            public function listVisible(?string $status = null, ?string $kind = null, int $limit = 50, ?string $afterId = null, array $companyIds = []): array
            {
                return [];
            }

            public function updateWithOutbox(Project $updated, int $expectedVersion, string $accountId, string $operationId, string $idempotencyKey, string $eventType, array $outboxPayload, ?string $traceparent = null): Project
            {
                return $updated;
            }

            public function bumpAclEpochWithOutbox(string $projectId, string $accountId, string $operationId, string $idempotencyKey, string $eventType, callable $payloadBuilder, ?string $traceparent = null, ?callable $inTxMutation = null): Project
            {
                throw new RuntimeException('Unused');
            }

            public function markProvisioningState(string $projectId, string $provisioningState): void
            {
                $this->stateRef = $provisioningState;
            }
        };

        $callBudgets = [];
        $provisioner = new class($nowNs, $callBudgets) implements ProjectWorkspaceProvisioner {
            /**
             * @param list<array{step: string, budget: int}> $budgetsRef
             */
            public function __construct(
                private int &$nowNsRef,
                private array &$budgetsRef,
            ) {}

            public function ensureEntityDrive(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $seedFolders = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                $this->budgetsRef[] = ['step' => 'drive', 'budget' => $remainingBudgetMs];
                // Simulate drive RPC consuming 350ms out of 500ms, leaving 150ms (< 201ms!)
                $this->nowNsRef += 350_000_000;

                return ['drive_id' => $project->driveId, 'root_node_id' => '0194f3a0-6666-7000-8000-000000000006'];
            }

            public function ensureProjectSpace(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $memberUserIds = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                $this->budgetsRef[] = ['step' => 'chat', 'budget' => $remainingBudgetMs];

                return ['space_id' => $project->chatSpaceId, 'created' => true];
            }

            public function ensureProjectFeedGroup(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $initialMemberIds = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                $this->budgetsRef[] = ['step' => 'feed', 'budget' => $remainingBudgetMs];

                return ['group_id' => $project->feedGroupId, 'created' => true];
            }
        };

        $orchestrator = new ProjectProvisioningOrchestrator($provisioner, $repo, $clock);
        $project = $this->makeProject();

        try {
            $ignored = $orchestrator->provisionWorkspace($project, self::ACCOUNT_ID, self::ACTOR_ID, self::OPERATION_ID, 'idem-mono', 500);
            unset($ignored);
            self::fail('Expected call #2 to abort when monotonic remaining budget dropped below 201ms.');
        } catch (DomainProblem $problem) {
            self::assertSame('projects.wire_deadline_budget_insufficient', $problem->errorCode);
            self::assertSame(150, $problem->context['remaining_budget_ms']);
        }

        self::assertSame([['step' => 'drive', 'budget' => 500]], $callBudgets);
        self::assertNull($markedState);
    }

    private function makeProject(): Project
    {
        return new Project(
            id: self::PROJECT_ID,
            companyId: self::COMPANY_ID,
            code: 'PRJ-WIRE',
            title: 'Wire Provisioned Project',
            kind: 'project',
            visibility: 'private',
            status: 'active',
            driveId: '0194f3a0-7777-7000-8000-000000000007',
            chatSpaceId: '0194f3a0-8888-7000-8000-000000000008',
            feedGroupId: '0194f3a0-9999-7000-8000-000000000009',
            provisioningState: 'provisioning',
            aclEpoch: 1,
            version: 1,
            ownerUserId: self::ACTOR_ID,
        );
    }

    /**
     * @param list<WireRequest> $sentRequests
     */
    private function createSignedWireClient(array &$sentRequests): WireClient
    {
        $headers = new WireHeaderConfig(
            prefix: 'FlexCrm',
            localCell: 'crm',
            cells: ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
            controlPlaneCell: 'central',
        );
        $secret = str_repeat('k', 32);
        $keyRing = new class($secret) implements KeyRingInterface {
            public function __construct(private readonly string $secret) {}

            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey($issuerCell.'-k1', $this->secret);
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return new WireKey($kid, $this->secret);
            }
        };

        $protocol = new WireProtocol($headers, $keyRing, nonceStore: new InMemoryRingNonceStore());
        $project = $this->makeProject();

        $transport = new class($sentRequests, $keyRing, $project) implements WireTransportInterface {
            /**
             * @param list<WireRequest> $sentRef
             */
            public function __construct(
                private array &$sentRef,
                private readonly KeyRingInterface $keyRing,
                private readonly Project $project,
            ) {}

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                $this->sentRef[] = $request;
                $receiverHeaders = new WireHeaderConfig(
                    prefix: 'FlexCrm',
                    localCell: $audienceCell,
                    cells: ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
                    controlPlaneCell: 'central',
                );
                $receiverProtocol = new WireProtocol($receiverHeaders, $this->keyRing, nonceStore: new InMemoryRingNonceStore());

                [$op, $respPayload] = match ($audienceCell) {
                    'files' => [
                        new WireOperation(WireDriveProvisioningClient::OPERATION_ID, 'POST', WireDriveProvisioningClient::PATH),
                        ['drive_id' => $this->project->driveId, 'root_node_id' => '0194f3a0-6666-7000-8000-000000000006'],
                    ],
                    'messenger' => [
                        new WireOperation(WireMessengerProvisioningClient::OPERATION_ID, 'POST', WireMessengerProvisioningClient::PATH),
                        ['channelId' => $this->project->chatSpaceId, 'projectId' => $this->project->id, 'created' => true],
                    ],
                    'feed' => [
                        new WireOperation(WireFeedProvisioningClient::OPERATION_ID, 'POST', WireFeedProvisioningClient::PATH),
                        ['groupId' => $this->project->feedGroupId, 'projectId' => $this->project->id, 'created' => true],
                    ],
                    default => [
                        new WireOperation('unknown.op', 'POST', $request->path),
                        ['ok' => true],
                    ],
                };

                $call = $receiverProtocol->verifyRequest($request, $op);

                return $receiverProtocol->response($call, WireResult::applied((object) $respPayload));
            }
        };

        return new WireClient($protocol, $transport, static fn (): array => []);
    }

    private function createConnectionWithTxDepth(int $depth): ConnectionInterface
    {
        return new class($depth) implements ConnectionInterface {
            public function __construct(private int $depth) {}

            public function table($table, $as = null)
            {
                throw new RuntimeException('Unused');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from [];
            }

            public function insert($query, $bindings = []): bool
            {
                return true;
            }

            public function update($query, $bindings = []): int
            {
                return 0;
            }

            public function delete($query, $bindings = []): int
            {
                return 0;
            }

            public function statement($query, $bindings = []): bool
            {
                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                return 0;
            }

            public function unprepared($query): bool
            {
                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                return $callback($this);
            }

            public function beginTransaction(): void
            {
                ++$this->depth;
            }

            public function commit(): void
            {
                $this->depth = max(0, $this->depth - 1);
            }

            public function rollBack($toLevel = null): void
            {
                $this->depth = 0;
            }

            public function transactionLevel(): int
            {
                return $this->depth;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }

            public function getDatabaseName(): string
            {
                return 'acc_test';
            }
        };
    }
}
