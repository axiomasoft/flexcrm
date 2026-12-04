<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationChannel;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexCrm\Modules\Sales\Application\Actions\IngestOmnichannelConversationAction;
use FlexCrm\Modules\Sales\Application\Actions\IngestOmnichannelConversationInput;
use FlexCrm\Modules\Sales\Application\Actions\MergeSalesEntitiesAction;
use FlexCrm\Modules\Sales\Application\Actions\MoveDealStageAction;
use FlexCrm\Modules\Sales\Application\Actions\RecordMarketingConsentAction;
use FlexCrm\Modules\Sales\Application\Actions\UpdateDealAction;
use FlexCrm\Modules\Sales\Application\Actions\UpdateDealInput;
use FlexCrm\Modules\Sales\Application\Actions\ConvertLeadAction;
use FlexCrm\Modules\Sales\Application\Services\DealClosingOrchestrationService;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRequestRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\TimelineRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Pg\PgCompanyRepository;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Pg\PgDealRepository;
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

        // Positive: canonical FlexCrm-* headers pass
        IngestOmnichannelConversationAction::assertWireBoundaryHeaders([
            'FlexCrm-Signature' => 'sig-ok',
            'FlexCrm-Deadline-Remaining-Ms' => '350',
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

        // Negative 2: deadline remaining < 151ms -> wire.deadline_exceeded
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
            $action->execute(new IngestOmnichannelConversationInput(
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
            $updateAction->execute(new UpdateDealInput(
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
            $moveAction->execute(new \FlexCrm\Modules\Sales\Application\Actions\MoveDealStageInput(
                dealId: $dealId,
                targetStageId: UuidV7::generate(),
                expectedVersion: 4,
            ), $ctx);
            self::fail('Expected 409 sales.version_conflict on MoveDealStageAction.');
        } catch (DomainProblem $problem) {
            self::assertSame('sales.version_conflict', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        // Verify PgCompanyRepository uses PG 19 ON CONFLICT DO SELECT FOR UPDATE RETURNING *
        $capturedSql = [];
        $upsertConn = $this->createStub(ConnectionInterface::class);
        $upsertConn->method('selectOne')->willReturnCallback(function (string $sql) use (&$capturedSql): object {
            $capturedSql[] = $sql;

            return (object) ['id' => UuidV7::generate(), 'entity_id' => UuidV7::generate(), 'version' => 1, 'title' => 'Test Co', 'inn' => '7707083893'];
        });
        $pgCompanies = new PgCompanyRepository($upsertConn);
        $res = $pgCompanies->upsertByIdentifier($ctx->accountId->value, (string) $ctx->activeCompanyId?->value, $ctx->actorUserId->value, 'inn', '7707083893', ['title' => 'Test Co', 'inn' => '7707083893'], $ctx);
        self::assertTrue($res['created']);
        self::assertStringContainsString('ON CONFLICT (account_id, entity_kind, normalized_type, normalized_value)', $capturedSql[0]);
        self::assertStringContainsString('DO SELECT FOR UPDATE RETURNING *', $capturedSql[0]);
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
            monotonicClockNs: static fn (): int => hrtime(true),
            schemaValidator: static function (array $input, array $schema): void {},
            scopeResolver: static fn (OperationRequestEnvelope $env, CompiledOperationSpec $spec): ScopeContext => ScopeContext::forTenant(
                product: 'flexcrm',
                accountId: UuidV7::generate(),
                companyId: UuidV7::generate(),
                visibleCompanyIds: [],
                actorUserId: UuidV7::generate(),
                activeRoleId: UuidV7::generate(),
                schemas: ['sales', 'pg_temp'],
            ),
            tariffGate: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            permissionGate: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $input): void {
                if ($spec->operationId === 'sales.entities.merge') {
                    throw new DomainProblem(ProblemCategory::Authorization, 'access.permission_denied', 'Missing sales.entity.merge permission.');
                }
            },
            flsWriteGuard: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $input): void {},
            confirmationGate: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $input, ?string $ticket): void {
                if ($ticket === null || ! str_starts_with($ticket, 'at1:')) {
                    throw new DomainProblem(ProblemCategory::PreconditionFailed, 'confirmation_required', 'Missing valid ConfirmationGate ticket.', httpStatusOverride: 428);
                }
            },
            rateLimiter: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            contextFactory: static fn (ScopeContext $scope, OperationRequestEnvelope $env, CompiledOperationSpec $spec): OperationContext => $this->makeContext('mcp'),
            epochFenceVerifier: static function (ConnectionInterface $tx, ScopeContext $scope): void {},
            idempotencyFence: static fn (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest): null => null,
            idempotencyStore: static function (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest, mixed $res): void {},
            inputHydrator: static fn (string $class, array $input): object => new \stdClass(),
            handlerResolver: static fn (string $class): object => new \stdClass(),
            flsReadProjector: static fn (ScopeContext $scope, CompiledOperationSpec $spec, array $payload): array => $payload,
            dirtySetSignaler: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
        );

        $pipeline = new OperationPipeline($hooks, $conn);

        foreach ($hitlOps as $opId => $expectedClass) {
            $spec = $byOpId[$opId];
            self::assertSame($expectedClass, $spec->handlerClass);
            self::assertSame('required_confirmation_gate', $spec->hitlPolicy);

            $env = new OperationRequestEnvelope(
                channel: OperationChannel::MCP,
                operationId: $opId,
                rawJsonBody: '{}',
                deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
                idempotencyKey: 'idem-'.UuidV7::generate(),
                approvalTicket: null,
            );

            try {
                $_res = $pipeline->execute($spec, $env);
                self::fail("Expected fail-closed rejection on {$opId}.");
            } catch (DomainProblem $problem) {
                $expectedCode = $opId === 'sales.entities.merge' ? 'access.permission_denied' : 'confirmation_required';
                self::assertSame($expectedCode, $problem->errorCode);
            }
        }
    }

    private function makeContext(string $channel, ?string $callerCell = null): OperationContext
    {
        $companyId = SdkUuidV7::fromString(UuidV7::generate());

        return new OperationContext(
            accountId: SdkUuidV7::fromString(UuidV7::generate()),
            activeCompanyId: $companyId,
            companyMode: 'scoped',
            visibleCompanyIds: [$companyId->value],
            actorUserId: SdkUuidV7::fromString(UuidV7::generate()),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'int-'.UuidV7::generate(),
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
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
