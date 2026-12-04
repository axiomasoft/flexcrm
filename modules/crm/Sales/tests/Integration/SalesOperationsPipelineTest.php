<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationChannel;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Sales\Application\Actions\IngestOmnichannelConversationAction;
use FlexCrm\Modules\Sales\Application\Actions\IngestOmnichannelConversationInput;
use FlexCrm\Modules\Sales\Application\Actions\LogActivityAction;
use FlexCrm\Modules\Sales\Application\Actions\LogActivityInput;
use FlexCrm\Modules\Sales\Application\Actions\MergeSalesEntitiesAction;
use FlexCrm\Modules\Sales\Application\Actions\MoveDealStageAction;
use FlexCrm\Modules\Sales\Application\Actions\RecordMarketingConsentAction;
use FlexCrm\Modules\Sales\Application\Actions\SyncDealQuoteSnapshotAction;
use FlexCrm\Modules\Sales\Application\Actions\SyncDealQuoteSnapshotInput;
use FlexCrm\Modules\Sales\Application\Actions\UpdateDealAction;
use FlexCrm\Modules\Sales\Application\Actions\UpdateDealInput;
use FlexCrm\Modules\Sales\Application\Actions\ConvertLeadAction;
use FlexCrm\Modules\Sales\Application\Services\DealClosingOrchestrationService;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRequestRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\TimelineRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Pg\PgCompanyRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Pg\PgDealRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Pg\PgTimelineRepository;
use FlexCrm\Modules\Sales\Infrastructure\Wire\WireEntityRelationGateway;
use FlexCrm\Modules\Sales\Presentation\Manifest\SalesModuleManifest;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/Unit/bootstrap.php';

final class SalesOperationsPipelineTest extends TestCase
{
    public function testIngestOmnichannelWireValidatesHeadersDeadlineAndPersistsRequestAndActivity(): void
    {
        $ctx = $this->makeContext('wire', 'messenger');
        $pipelineId = UuidV7::generate();
        $openStageId = UuidV7::generate();

        $requests = new StubLeadRequestRepo();
        $pipelines = new StubPipelineRepo($pipelineId, $openStageId);
        $timeline = new StubTimelineRepo();

        $action = new IngestOmnichannelConversationAction($requests, $pipelines, $timeline);

        // Positive: canonical FlexCrm-* and N-1 legacy X-FlexCrm-* headers pass
        IngestOmnichannelConversationAction::assertWireBoundaryHeaders([
            'FlexCrm-Signature' => 'sig-ok',
            'FlexCrm-Deadline-Remaining-Ms' => '350',
        ]);
        IngestOmnichannelConversationAction::assertWireBoundaryHeaders([
            'X-FlexCrm-Signature' => 'sig-legacy-ok',
            'X-FlexCrm-Deadline-Remaining-Ms' => '350',
        ]);

        $out = $action->execute(new IngestOmnichannelConversationInput(
            channel: 'messenger',
            threadKey: 'tg:chat:42',
            receivedAtIso: '2026-12-04T06:00:00+00:00',
            subject: 'Customer inbound message',
            messengerChannelId: UuidV7::generate(),
            identityType: 'phone',
            normalizedIdentity: '+79990001122',
            deadlineRemainingMs: 350,
        ), $ctx);

        self::assertSame('ingested', $out->status);
        self::assertSame('messenger', $out->channel);
        self::assertCount(1, $requests->created);
        self::assertCount(1, $timeline->activities);

        // Negative 1: conflicting FlexCrm-Signature vs X-FlexCrm-Signature -> wire.header_conflict
        try {
            IngestOmnichannelConversationAction::assertWireBoundaryHeaders([
                'FlexCrm-Signature' => 'sig-a',
                'X-FlexCrm-Signature' => 'sig-b',
                'FlexCrm-Deadline-Remaining-Ms' => '350',
            ]);
            self::fail('Expected wire.header_conflict.');
        } catch (DomainProblem $problem) {
            self::assertSame('wire.header_conflict', $problem->errorCode);
        }

        // Negative 2: deadline remaining < 151ms (canonical or N-1 legacy) -> wire.deadline_exceeded
        try {
            IngestOmnichannelConversationAction::assertWireBoundaryHeaders([
                'FlexCrm-Signature' => 'sig-ok',
                'FlexCrm-Deadline-Remaining-Ms' => '150',
            ]);
            self::fail('Expected wire.deadline_exceeded.');
        } catch (DomainProblem $problem) {
            self::assertSame('wire.deadline_exceeded', $problem->errorCode);
        }

        try {
            IngestOmnichannelConversationAction::assertWireBoundaryHeaders([
                'X-FlexCrm-Signature' => 'sig-legacy',
                'X-FlexCrm-Deadline-Remaining-Ms' => '150',
            ]);
            self::fail('Expected wire.deadline_exceeded for legacy X-FlexCrm-Deadline-Remaining-Ms.');
        } catch (DomainProblem $problem) {
            self::assertSame('wire.deadline_exceeded', $problem->errorCode);
        }

        try {
            $_res = $action->execute(new IngestOmnichannelConversationInput(
                channel: 'messenger',
                threadKey: 'tg:chat:43',
                receivedAtIso: '2026-12-04T06:00:00+00:00',
                subject: 'Expired',
                deadlineRemainingMs: 120,
            ), $ctx);
            self::fail('Expected wire.deadline_exceeded inside execute().');
        } catch (DomainProblem $problem) {
            self::assertSame('wire.deadline_exceeded', $problem->errorCode);
        }
    }

    public function testUpdateDealOccConflictAndPgOnConflictSqlGeneration(): void
    {
        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('selectOne')->willReturn(null);

        $pgDeals = new PgDealRepository($conn);
        $updateAction = new UpdateDealAction($pgDeals);
        $ctx = $this->makeContext('rest');

        // Stale expectedVersion returns 0 rows -> 409 sales.version_conflict
        try {
            $_res = $updateAction->execute(new UpdateDealInput(
                dealId: UuidV7::generate(),
                expectedVersion: 1,
                title: 'Stale write',
            ), $ctx);
            self::fail('Expected 409 sales.version_conflict.');
        } catch (DomainProblem $problem) {
            self::assertSame('sales.version_conflict', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        // MoveDealStageAction stale expectedVersion -> 409 sales.version_conflict
        $dealId = UuidV7::generate();
        $connWithDeal = $this->createStub(ConnectionInterface::class);
        $connWithDeal->method('selectOne')->willReturn((object) [
            'id' => $dealId,
            'company_id' => $ctx->activeCompanyId?->value,
            'pipeline_id' => UuidV7::generate(),
            'stage_id' => UuidV7::generate(),
            'owner_user_id' => $ctx->actorUserId->value,
            'dept_path' => 'root',
            'title' => 'Deal',
            'status' => 'open',
            'amount_minor' => 1000,
            'amount_currency' => 'RUB',
            'version' => 5,
        ]);
        $moveAction = new MoveDealStageAction(new DealClosingOrchestrationService(
            new PgDealRepository($connWithDeal),
            new StubPipelineRepo(UuidV7::generate(), UuidV7::generate()),
        ));
        try {
            $_res = $moveAction->execute(new \FlexCrm\Modules\Sales\Application\Actions\MoveDealStageInput(
                dealId: $dealId,
                targetStageId: UuidV7::generate(),
                expectedVersion: 4,
            ), $ctx);
            self::fail('Expected 409 sales.version_conflict on MoveDealStageAction.');
        } catch (DomainProblem $problem) {
            self::assertSame('sales.version_conflict', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        // Verify PgCompanyRepository uses PG 19 ON CONFLICT DO SELECT FOR UPDATE RETURNING * and persists ogrn
        $capturedSql = [];
        $capturedBindings = [];
        $upsertConn = $this->createStub(ConnectionInterface::class);
        $upsertConn->method('selectOne')->willReturnCallback(function (string $sql, array $bindings = []) use (&$capturedSql, &$capturedBindings): object {
            $capturedSql[] = $sql;
            $capturedBindings[] = $bindings;

            if (str_contains($sql, 'counterparty_identifiers')) {
                return (object) ['id' => $bindings[0], 'entity_id' => $bindings[3], 'version' => 1];
            }

            return (object) [
                'id' => $bindings[0],
                'version' => 1,
                'title' => 'Test Co',
                'inn' => '7707083893',
                'ogrn' => '1027700132195',
            ];
        });
        $pgCompanies = new PgCompanyRepository($upsertConn);
        $res = $pgCompanies->upsertByIdentifier(
            $ctx->accountId->value,
            (string) $ctx->activeCompanyId?->value,
            $ctx->actorUserId->value,
            'inn',
            '7707083893',
            ['title' => 'Test Co', 'inn' => '7707083893', 'ogrn' => '1027700132195'],
            $ctx,
        );
        self::assertTrue($res['created']);
        self::assertSame('1027700132195', $res['record']['ogrn']);
        self::assertStringContainsString('ON CONFLICT (account_id, entity_kind, normalized_type, normalized_value)', $capturedSql[0]);
        self::assertStringContainsString('DO SELECT FOR UPDATE RETURNING *', $capturedSql[0]);
        self::assertStringContainsString('ogrn', $capturedSql[1]);
        self::assertContains('1027700132195', $capturedBindings[1]);

        // Second upsert with existing counterparty_identifiers row returns created === false
        $existingEntityId = UuidV7::generate();
        $existingConn = $this->createStub(ConnectionInterface::class);
        $existingConn->method('selectOne')->willReturnCallback(function (string $sql) use ($existingEntityId): object {
            if (str_contains($sql, 'counterparty_identifiers')) {
                return (object) ['id' => UuidV7::generate(), 'entity_id' => $existingEntityId, 'version' => 1];
            }

            return (object) ['id' => $existingEntityId, 'version' => 2, 'title' => 'Test Co', 'inn' => '7707083893', 'ogrn' => '1027700132195'];
        });
        $res2 = (new PgCompanyRepository($existingConn))->upsertByIdentifier(
            $ctx->accountId->value,
            (string) $ctx->activeCompanyId?->value,
            $ctx->actorUserId->value,
            'inn',
            '7707083893',
            ['title' => 'Test Co', 'inn' => '7707083893', 'ogrn' => '1027700132195'],
            $ctx,
        );
        self::assertFalse($res2['created']);
        self::assertSame($existingEntityId, $res2['record']['id']);
    }

    public function testHitlActionsFailClosedWithoutConfirmationGateTicketAndMergeRequiresPermission(): void
    {
        $root = dirname(__DIR__, 5);
        if (! class_exists(SdkManifestBridge::class)) {
            require_once $root.'/tools/src/Manifest/SdkManifestBridge.php';
        }

        $manifest = new SalesModuleManifest();
        $bridge = new SdkManifestBridge();
        $moduleSpec = $bridge->bridgeModuleManifest($manifest);
        /** @var array<string, CompiledOperationSpec> $byOpId */
        $byOpId = [];
        foreach ($moduleSpec->operations as $op) {
            $byOpId[$op->operationId] = $op;
        }

        $hitlOps = [
            'sales.leads.convert' => ConvertLeadAction::class,
            'sales.deal.move_stage' => MoveDealStageAction::class,
            'sales.marketing.record_consent' => RecordMarketingConsentAction::class,
            'sales.entities.merge' => MergeSalesEntitiesAction::class,
        ];

        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('transactionLevel')->willReturn(0);

        $hooks = new PipelineHooks(
            schemaValidatorFn: static function (array $input, array $schema): void {},
            scopeResolverFn: static fn (OperationRequestEnvelope $env, CompiledOperationSpec $spec): ScopeContext => new ScopeContext(
                gucPrefix: 'flexcrm',
                accountId: UuidV7::generate(),
                incarnation: '1',
                scopeId: UuidV7::generate(),
                scopeMode: ScopeMode::Scoped,
                visibleScopeIds: [],
                actorId: UuidV7::generate(),
                activeRoleId: UuidV7::generate(),
                searchPath: SchemaSearchPath::from('sales,ext,pg_temp'),
            ),
            tariffGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            permissionGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $input): void {
                if ($spec->operationId === 'sales.entities.merge') {
                    throw new DomainProblem(ProblemCategory::Authorization, 'access.permission_denied', 'Missing sales.entity.merge permission.');
                }
            },
            flsWriteGuardFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $input): void {},
            confirmationGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $input, ?string $ticket): void {
                if ($ticket === null || ! str_starts_with($ticket, 'at1:')) {
                    throw new DomainProblem(ProblemCategory::PreconditionFailed, 'access.confirmation_required', 'Missing valid ConfirmationGate ticket.', httpStatusOverride: 428);
                }
            },
            rateLimiterFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            epochFenceVerifierFn: static function (ConnectionInterface $tx, ScopeContext $scope): void {},
            idempotencyFenceFn: static fn (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest): ?OperationResultEnvelope => null,
            idempotencyStoreFn: static function (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest, OperationResultEnvelope $res): void {},
            inputHydratorFn: static fn (string $class, array $input): object => new \stdClass(),
            handlerResolverFn: static fn (string $class): object => new \stdClass(),
            flsReadProjectorFn: static fn (ScopeContext $scope, CompiledOperationSpec $spec, array $payload): array => $payload,
            dirtySetSignalerFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            monotonicClockNsFn: static fn (): int => hrtime(true),
            contextFactoryFn: fn (ScopeContext $scope, OperationRequestEnvelope $env, CompiledOperationSpec $spec): OperationContext => $this->makeContext('mcp'),
        );

        $pipeline = new OperationPipeline($hooks, $conn);

        foreach ($hitlOps as $opId => $expectedClass) {
            $spec = $byOpId[$opId];
            self::assertSame($expectedClass, $spec->handlerClass);
            self::assertSame('required_confirmation_gate', $spec->hitlPolicy);

            $env = new OperationRequestEnvelope(
                channel: OperationChannel::MCP,
                rawJsonBody: '{}',
                routeParams: [],
                queryParams: [],
                headers: [],
                traceId: 'trace-'.$opId,
                deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
                idempotencyKey: 'idem-'.UuidV7::generate(),
                approvalTicket: null,
            );

            try {
                $_res = $pipeline->execute($spec, $env);
                self::fail("Expected fail-closed rejection on {$opId}.");
            } catch (DomainProblem $problem) {
                $expectedCode = $opId === 'sales.entities.merge' ? 'access.permission_denied' : 'access.confirmation_required';
                self::assertSame($expectedCode, $problem->errorCode);
            }
        }
    }

    public function testWireGatewayDeadlineBudgetQuoteSnapshotIdempotencyAndTimelineDeptPath(): void
    {
        // 1. WireEntityRelationGateway fails closed on monotonic deadline < 201ms (S03)
        $closedConn = $this->createStub(ConnectionInterface::class);
        $closedConn->method('transactionLevel')->willReturn(0);
        $wireClient = new WireClient(
            protocol: new WireProtocol(
                headers: new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm'], 'central'),
                keys: $this->createStub(KeyRingInterface::class),
            ),
            transport: $this->createStub(WireTransportInterface::class),
            activeConnections: static fn (): array => [],
        );
        $gateway = new WireEntityRelationGateway(
            connection: $closedConn,
            wireClient: $wireClient,
            wireContextFactory: static function (OperationContext $ctx): WireContext {
                throw new \LogicException('WireContext factory must not run when monotonic deadline < 201ms.');
            },
        );

        $expiredCtx = $this->makeContext('rest', deadlineOffsetNs: 50_000_000);
        try {
            $_rel = $gateway->linkRelation(
                companyId: (string) $expiredCtx->activeCompanyId?->value,
                sourceType: 'sales.contact',
                sourceId: UuidV7::generate(),
                targetType: 'sales.company',
                targetId: UuidV7::generate(),
                relationKind: 'former_employee',
                metadata: [],
                ctx: $expiredCtx,
            );
            self::fail('Expected wire.deadline_exceeded when monotonic deadline < 201ms.');
        } catch (DomainProblem $problem) {
            self::assertSame('wire.deadline_exceeded', $problem->errorCode);
            self::assertSame(408, $problem->httpStatus());
        }

        // 2. PgDealRepository::saveQuoteSnapshot() persists quote_version with monotonic ON CONFLICT upsert
        $quoteSql = '';
        $quoteBindings = [];
        $quoteConn = $this->createStub(ConnectionInterface::class);
        $quoteConn->method('selectOne')->willReturnCallback(function (string $sql, array $bindings = []) use (&$quoteSql, &$quoteBindings): object {
            $quoteSql = $sql;
            $quoteBindings = $bindings;

            return (object) ['id' => $bindings[0], 'quote_version' => $bindings[4]];
        });
        $syncAction = new SyncDealQuoteSnapshotAction(new PgDealRepository($quoteConn));
        $syncOut = $syncAction->execute(new SyncDealQuoteSnapshotInput(
            dealId: UuidV7::generate(),
            commerceQuoteId: UuidV7::generate(),
            quoteVersion: 4,
            totalNetMinor: 100_000,
            totalVatMinor: 22_000,
            totalGrossMinor: 122_000,
        ), $this->makeContext('in_process'));
        self::assertSame(4, $syncOut->quoteVersion);
        self::assertStringContainsString('quote_version', $quoteSql);
        self::assertStringContainsString('ON CONFLICT (company_id, deal_id, commerce_quote_id) DO UPDATE', $quoteSql);
        self::assertStringContainsString('WHERE EXCLUDED.quote_version >= sales.deal_quote_snapshots.quote_version', $quoteSql);
        self::assertSame(4, $quoteBindings[4]);

        // 3. LogActivityAction + PgTimelineRepository::appendEntry() persist visibility_scope and dept_path (S08)
        $timelineSql = [];
        $timelineBindings = [];
        $timelineConn = $this->createStub(ConnectionInterface::class);
        $timelineConn->method('selectOne')->willReturnCallback(function (string $sql, array $bindings = []) use (&$timelineSql, &$timelineBindings): object {
            $timelineSql[] = $sql;
            $timelineBindings[] = $bindings;

            return (object) [
                'id' => $bindings[0],
                'company_id' => $bindings[1],
                'visibility_scope' => $bindings[6] ?? 'internal_team',
                'occurred_at' => '2026-12-04T06:00:00Z',
            ];
        });
        $logAction = new LogActivityAction(new PgTimelineRepository($timelineConn));
        $deptCtx = $this->makeContext('rest', orgScopeLtree: 'root.sales.team_a');
        $logOut = $logAction->execute(new LogActivityInput(
            entityType: 'sales.deal',
            entityId: UuidV7::generate(),
            activityKind: 'call',
            subject: 'Discovery call',
            visibilityScope: 'finance_restricted',
        ), $deptCtx);
        self::assertNotEmpty($logOut->timelineEntryId);
        self::assertStringContainsString('visibility_scope, dept_path', $timelineSql[1]);
        self::assertStringContainsString('CAST(? AS ext.ltree)', $timelineSql[1]);
        self::assertSame('finance_restricted', $timelineBindings[1][6]);
        self::assertSame('root.sales.team_a', $timelineBindings[1][7]);
    }

    private function makeContext(
        string $channel,
        ?string $callerCell = null,
        int $deadlineOffsetNs = 5_000_000_000,
        string $orgScopeLtree = 'root',
    ): OperationContext {
        $companyId = SdkUuidV7::fromString(UuidV7::generate());

        return new OperationContext(
            accountId: SdkUuidV7::fromString(UuidV7::generate()),
            activeCompanyId: $companyId,
            companyMode: 'scoped',
            visibleCompanyIds: [$companyId->value],
            actorUserId: SdkUuidV7::fromString(UuidV7::generate()),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: $orgScopeLtree,
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'int-'.UuidV7::generate(),
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + $deadlineOffsetNs,
            channel: $channel,
            callerCell: $callerCell,
        );
    }
}

final class StubLeadRequestRepo implements LeadRequestRepository
{
    /** @var list<array<string, mixed>> */
    public array $created = [];

    public function findById(string $companyId, string $requestId): ?array { return null; }
    public function findForUpdate(string $companyId, string $requestId): ?array { return null; }
    public function create(array $attributes, OperationContext $ctx): array { $this->created[] = $attributes; return $attributes; }
    public function markQualified(string $companyId, string $requestId, int $expectedVersion, array $conversionRefs): array { return $conversionRefs; }
    public function search(string $companyId, ?string $query = null, ?string $status = null, int $limit = 25, ?string $after = null): array { return $this->created; }
}

final class StubPipelineRepo implements PipelineRepository
{
    public function __construct(private string $pipelineId, private string $stageId) {}
    public function findPipelineById(string $companyId, string $pipelineId): ?array { return ['id' => $pipelineId, 'company_id' => $companyId, 'lead_mode' => 'optional']; }
    public function findDefaultPipeline(string $companyId): ?array { return ['id' => $this->pipelineId, 'company_id' => $companyId, 'lead_mode' => 'optional']; }
    public function findStageById(string $companyId, string $stageId): ?array { return ['id' => $stageId, 'company_id' => $companyId, 'pipeline_id' => $this->pipelineId, 'code' => 'open', 'title' => 'Open', 'semantics' => 'open']; }
    public function findStageBySemantics(string $companyId, string $pipelineId, string $semantics): ?array { return ['id' => $this->stageId, 'company_id' => $companyId, 'pipeline_id' => $pipelineId, 'code' => $semantics, 'title' => $semantics, 'semantics' => $semantics]; }
    public function listPipelinesWithStages(string $companyId): array { return []; }
    public function resolveLeadMode(string $companyId, ?string $pipelineId = null): string { return 'optional'; }
}

final class StubTimelineRepo implements TimelineRepository
{
    /** @var list<array<string, mixed>> */
    public array $activities = [];
    public function appendEntry(array $entry): array { return $entry; }
    public function recordActivity(array $activity): array { $this->activities[] = $activity; return $activity; }
    public function listTimeline(string $companyId, string $entityType, string $entityId, int $limit = 50, ?string $beforeOccurredAt = null): array { return []; }
}
