<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Application\Actions\ConvertLeadAction;
use FlexCrm\Modules\Sales\Application\Actions\ConvertLeadInput;
use FlexCrm\Modules\Sales\Application\Actions\CreateDealAction;
use FlexCrm\Modules\Sales\Application\Actions\CreateDealInput;
use FlexCrm\Modules\Sales\Application\Actions\FinalizeDealWonAction;
use FlexCrm\Modules\Sales\Application\Actions\FinalizeDealWonInput;
use FlexCrm\Modules\Sales\Application\Actions\MoveDealStageAction;
use FlexCrm\Modules\Sales\Application\Actions\MoveDealStageInput;
use FlexCrm\Modules\Sales\Application\Actions\QualifyRequestAction;
use FlexCrm\Modules\Sales\Application\Actions\QualifyRequestInput;
use FlexCrm\Modules\Sales\Application\Actions\SyncDealQuoteSnapshotAction;
use FlexCrm\Modules\Sales\Application\Actions\SyncDealQuoteSnapshotInput;
use FlexCrm\Modules\Sales\Application\Actions\UpsertCompanyAction;
use FlexCrm\Modules\Sales\Application\Actions\UpsertCompanyInput;
use FlexCrm\Modules\Sales\Application\Actions\UpsertContactAction;
use FlexCrm\Modules\Sales\Application\Actions\UpsertContactInput;
use FlexCrm\Modules\Sales\Application\Services\ContactCompanyTransferService;
use FlexCrm\Modules\Sales\Application\Services\DealClosingOrchestrationService;
use FlexCrm\Modules\Sales\Domain\Contracts\CompanyRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\ContactRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\EntityRelationGateway;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRequestRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
use FlexCrm\Modules\Sales\Domain\Entities\Deal;
use FlexCrm\Modules\Sales\Domain\Entities\Lead;
use FlexCrm\Modules\Sales\Domain\Entities\LeadRequest;
use FlexCrm\Modules\Sales\Domain\Enums\DealClosingStatus;
use FlexCrm\Modules\Sales\Domain\Events\DealWonFinalized;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once __DIR__.'/bootstrap.php';

final class SalesDomainRulesTest extends TestCase
{
    public function testLeadModeDisabledQualifiesRequestDirectlyAndMandatoryBlocksDirectDeal(): void
    {
        $ctx = $this->makeContext();
        $pipelineDisabledId = UuidV7::generate();
        $pipelineMandatoryId = UuidV7::generate();
        $openStageDisabled = UuidV7::generate();
        $openStageMandatory = UuidV7::generate();
        $reqId = UuidV7::generate();

        $pipelines = new InMemoryPipelineRepo(
            pipelines: [
                $pipelineDisabledId => ['id' => $pipelineDisabledId, 'company_id' => $ctx->activeCompanyId?->value, 'code' => 'fast', 'title' => 'Fast', 'lead_mode' => 'disabled'],
                $pipelineMandatoryId => ['id' => $pipelineMandatoryId, 'company_id' => $ctx->activeCompanyId?->value, 'code' => 'ent', 'title' => 'Enterprise', 'lead_mode' => 'mandatory'],
            ],
            stages: [
                $openStageDisabled => ['id' => $openStageDisabled, 'company_id' => $ctx->activeCompanyId?->value, 'pipeline_id' => $pipelineDisabledId, 'code' => 'open', 'title' => 'Open', 'semantics' => 'open'],
                $openStageMandatory => ['id' => $openStageMandatory, 'company_id' => $ctx->activeCompanyId?->value, 'pipeline_id' => $pipelineMandatoryId, 'code' => 'open', 'title' => 'Open', 'semantics' => 'open'],
            ],
        );

        $requests = new InMemoryLeadRequestRepo([
            $reqId => [
                'id' => $reqId,
                'company_id' => $ctx->activeCompanyId?->value,
                'pipeline_id' => $pipelineDisabledId,
                'stage_id' => $openStageDisabled,
                'owner_user_id' => $ctx->actorUserId->value,
                'title' => 'Inbound enterprise inquiry',
                'status' => 'new',
                'version' => 1,
            ],
        ]);
        $leads = new InMemoryLeadRepo();
        $deals = new InMemoryDealRepo();
        $companies = new InMemoryCompanyRepo();
        $contacts = new InMemoryContactRepo();

        $qualify = new QualifyRequestAction($requests, $pipelines, $leads, $deals, $companies, $contacts);
        $out = $qualify->execute(new QualifyRequestInput(requestId: $reqId, expectedVersion: 1, amountMinor: 250_000), $ctx);

        self::assertSame('deal', $out->qualifiedKind);
        self::assertNotNull($deals->findById((string) $ctx->activeCompanyId?->value, $out->qualifiedEntityId));

        // Negative: lead_mode=mandatory blocks direct CreateDealAction without sourceLeadId
        $createDeal = new CreateDealAction($deals, $pipelines);
        try {
            $_res = $createDeal->execute(new CreateDealInput(title: 'Direct deal', pipelineId: $pipelineMandatoryId, amountMinor: 100_000), $ctx);
            self::fail('Expected DomainProblem sales.lead_conversion_required.');
        } catch (DomainProblem $problem) {
            self::assertSame('sales.lead_conversion_required', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        // Positive: creating a lead then converting it via ConvertLeadAction succeeds
        $leadId = UuidV7::generate();
        $leads->seed([
            'id' => $leadId,
            'company_id' => $ctx->activeCompanyId?->value,
            'pipeline_id' => $pipelineMandatoryId,
            'stage_id' => $openStageMandatory,
            'owner_user_id' => $ctx->actorUserId->value,
            'dept_path' => 'root',
            'title' => 'Qualified Lead',
            'status' => 'open',
            'estimated_amount_minor' => 500_000,
            'currency' => 'RUB',
            'version' => 1,
        ]);

        $convertLead = new ConvertLeadAction($leads, $deals, $pipelines);
        $convOut = $convertLead->execute(new ConvertLeadInput(leadId: $leadId, expectedVersion: 1), $ctx);
        self::assertSame($pipelineMandatoryId, $convOut->pipelineId);
        self::assertNotEmpty($convOut->dealId);
    }

    public function testMoveDealToWonEntersClosingApprovalPendingThenFinalizesWonAndEmitsEvent(): void
    {
        $ctx = $this->makeContext();
        $companyId = (string) $ctx->activeCompanyId?->value;
        $pipelineId = UuidV7::generate();
        $openStageId = UuidV7::generate();
        $wonStageId = UuidV7::generate();
        $dealId = UuidV7::generate();

        $pipelines = new InMemoryPipelineRepo(
            pipelines: [$pipelineId => ['id' => $pipelineId, 'company_id' => $companyId, 'code' => 'main', 'title' => 'Main', 'lead_mode' => 'optional']],
            stages: [
                $openStageId => ['id' => $openStageId, 'company_id' => $companyId, 'pipeline_id' => $pipelineId, 'code' => 'negotiation', 'title' => 'Negotiation', 'semantics' => 'open'],
                $wonStageId => ['id' => $wonStageId, 'company_id' => $companyId, 'pipeline_id' => $pipelineId, 'code' => 'won', 'title' => 'Won', 'semantics' => 'won'],
            ],
        );
        $deals = new InMemoryDealRepo([
            $dealId => [
                'id' => $dealId,
                'company_id' => $companyId,
                'pipeline_id' => $pipelineId,
                'stage_id' => $openStageId,
                'owner_user_id' => $ctx->actorUserId->value,
                'dept_path' => 'root',
                'title' => 'Enterprise Contract',
                'status' => 'open',
                'amount_minor' => 1_500_000,
                'amount_currency' => 'RUB',
                'version' => 1,
            ],
        ]);

        $orchestration = new DealClosingOrchestrationService($deals, $pipelines);
        $moveAction = new MoveDealStageAction($orchestration);
        $moveOut = $moveAction->execute(new MoveDealStageInput(dealId: $dealId, targetStageId: $wonStageId, expectedVersion: 1), $ctx);

        self::assertTrue($moveOut->closingApprovalPending);
        self::assertSame(DealClosingStatus::ClosingApprovalPending->value, $moveOut->status);
        self::assertSame($openStageId, $moveOut->currentStageId);
        self::assertSame(2, $moveOut->newVersion);
        self::assertSame(DealClosingOrchestrationService::CLOSING_APPROVAL_REQUESTED_EVENT, $deals->publishedEvents[0]->eventType());

        // Finalize via FinalizeDealWonAction on workflows.execution.completed.v1
        $finalizeAction = new FinalizeDealWonAction($orchestration);
        $wfExecId = UuidV7::generate();
        $finalOut = $finalizeAction->execute(new FinalizeDealWonInput(dealId: $dealId, workflowExecutionId: $wfExecId), $ctx);

        self::assertSame(DealClosingStatus::Won->value, $finalOut->status);
        self::assertSame($wonStageId, $finalOut->stageId);
        self::assertSame(3, $finalOut->version);

        $wonEvent = $deals->publishedEvents[count($deals->publishedEvents) - 1];
        self::assertInstanceOf(DealWonFinalized::class, $wonEvent);
        self::assertSame('sales.deal.won.v1', $wonEvent->eventType());
        self::assertSame($wfExecId, $wonEvent->payload()['workflow_execution_id']);
    }

    public function testContactCompanyTransferPreservesClosedDealsAndCreatesFormerEmployeeRelation(): void
    {
        $ctx = $this->makeContext();
        $companyId = (string) $ctx->activeCompanyId?->value;
        $oldClientCompanyId = UuidV7::generate();
        $newClientCompanyId = UuidV7::generate();
        $contactId = UuidV7::generate();
        $closedDealId = UuidV7::generate();

        $contacts = new InMemoryContactRepo([
            $contactId => [
                'id' => $contactId,
                'company_id' => $companyId,
                'owner_user_id' => $ctx->actorUserId->value,
                'dept_path' => 'root',
                'full_name' => 'Ivan Petrov',
                'email_norm' => 'ivan@old.example',
                'client_company_id' => $oldClientCompanyId,
                'version' => 1,
            ],
        ]);
        $deals = new InMemoryDealRepo([
            $closedDealId => [
                'id' => $closedDealId,
                'company_id' => $companyId,
                'pipeline_id' => UuidV7::generate(),
                'stage_id' => UuidV7::generate(),
                'client_company_id' => $oldClientCompanyId,
                'owner_user_id' => $ctx->actorUserId->value,
                'dept_path' => 'root',
                'title' => 'Historical Closed Deal',
                'status' => 'won',
                'amount_minor' => 900_000,
                'amount_currency' => 'RUB',
                'version' => 3,
            ],
        ]);
        $gateway = new SpyEntityRelationGateway();

        $service = new ContactCompanyTransferService($contacts, $gateway);
        $res = $service->transferCompany($contactId, $newClientCompanyId, 1, $ctx);

        self::assertTrue($res['former_employee_linked']);
        self::assertSame($oldClientCompanyId, $res['previous_client_company_id']);
        self::assertSame($newClientCompanyId, $res['contact']->clientCompanyId);
        self::assertCount(1, $gateway->calls);
        self::assertSame('former_employee', $gateway->calls[0]['relationKind']);
        self::assertSame('sales.contact', $gateway->calls[0]['sourceType']);
        self::assertSame($contactId, $gateway->calls[0]['sourceId']);
        self::assertSame('sales.company', $gateway->calls[0]['targetType']);
        self::assertSame($oldClientCompanyId, $gateway->calls[0]['targetId']);

        // Historical closed deal remains bound to previous company
        $persistedDeal = $deals->findById($companyId, $closedDealId);
        self::assertSame($oldClientCompanyId, $persistedDeal['client_company_id'] ?? null);
    }

    public function testUpsertCompanyAndContactAreIdempotentByNormalizedIdentifier(): void
    {
        $ctx = $this->makeContext();
        $companies = new InMemoryCompanyRepo();
        $contacts = new InMemoryContactRepo();
        $transfer = new ContactCompanyTransferService($contacts, new SpyEntityRelationGateway());

        $upsertCompany = new UpsertCompanyAction($companies);
        $firstCo = $upsertCompany->execute(new UpsertCompanyInput(title: 'Acme LLC', inn: '7707083893'), $ctx);
        $secondCo = $upsertCompany->execute(new UpsertCompanyInput(title: 'Acme LLC', inn: '7707083893'), $ctx);

        self::assertTrue($firstCo->created);
        self::assertFalse($secondCo->created);
        self::assertSame($firstCo->companyRecordId, $secondCo->companyRecordId);

        $upsertContact = new UpsertContactAction($contacts, $transfer);
        $firstCt = $upsertContact->execute(new UpsertContactInput(fullName: 'Anna Smirnova', email: 'ANNA@EXAMPLE.COM'), $ctx);
        $secondCt = $upsertContact->execute(new UpsertContactInput(fullName: 'Anna Smirnova', email: 'anna@example.com'), $ctx);

        self::assertTrue($firstCt->created);
        self::assertFalse($secondCt->created);
        self::assertSame($firstCt->contactId, $secondCt->contactId);
        self::assertSame('anna@example.com', $secondCt->emailNorm);
    }

    public function testEntitiesHaveZeroKanbanRankAndQuoteSnapshotUsesIntegerMinorUnits(): void
    {
        foreach ([Deal::class, Lead::class, LeadRequest::class] as $entityClass) {
            $ref = new ReflectionClass($entityClass);
            self::assertFalse($ref->hasProperty('kanbanRank'));
            self::assertFalse($ref->hasProperty('kanban_rank'));
        }

        $ctx = $this->makeContext();
        $deals = new InMemoryDealRepo();
        $syncAction = new SyncDealQuoteSnapshotAction($deals);
        $out = $syncAction->execute(new SyncDealQuoteSnapshotInput(
            dealId: UuidV7::generate(),
            commerceQuoteId: UuidV7::generate(),
            quoteVersion: 2,
            totalNetMinor: 100_000,
            totalVatMinor: 22_000,
            totalGrossMinor: 122_000,
            currency: 'RUB',
        ), $ctx);
        self::assertSame(122_000, $out->totalGrossMinor);
        self::assertSame(2, $out->quoteVersion);
    }

    private function makeContext(): OperationContext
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
            idempotencyKey: 'unit-'.UuidV7::generate(),
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }
}

final class InMemoryPipelineRepo implements PipelineRepository
{
    /**
     * @param array<string, array<string, mixed>> $pipelines
     * @param array<string, array<string, mixed>> $stages
     */
    public function __construct(
        private array $pipelines = [],
        private array $stages = [],
    ) {}

    public function findPipelineById(string $companyId, string $pipelineId): ?array
    {
        return $this->pipelines[$pipelineId] ?? null;
    }

    public function findDefaultPipeline(string $companyId): ?array
    {
        foreach ($this->pipelines as $p) {
            return $p;
        }

        return null;
    }

    public function findStageById(string $companyId, string $stageId): ?array
    {
        return $this->stages[$stageId] ?? null;
    }

    public function findStageBySemantics(string $companyId, string $pipelineId, string $semantics): ?array
    {
        foreach ($this->stages as $s) {
            if ($s['pipeline_id'] === $pipelineId && $s['semantics'] === $semantics) {
                return $s;
            }
        }

        return null;
    }

    public function listPipelinesWithStages(string $companyId): array
    {
        return [];
    }

    public function resolveLeadMode(string $companyId, ?string $pipelineId = null): string
    {
        $p = $pipelineId !== null ? ($this->pipelines[$pipelineId] ?? null) : $this->findDefaultPipeline($companyId);

        return (string) ($p['lead_mode'] ?? 'optional');
    }
}

final class InMemoryLeadRequestRepo implements LeadRequestRepository
{
    /** @param array<string, array<string, mixed>> $rows */
    public function __construct(private array $rows = []) {}

    public function findById(string $companyId, string $requestId): ?array { return $this->rows[$requestId] ?? null; }
    public function findForUpdate(string $companyId, string $requestId): ?array { return $this->rows[$requestId] ?? null; }

    public function create(array $attributes, OperationContext $ctx): array
    {
        $id = (string) ($attributes['id'] ?? UuidV7::generate());
        $this->rows[$id] = $attributes + ['id' => $id, 'version' => 1];

        return $this->rows[$id];
    }

    public function markQualified(string $companyId, string $requestId, int $expectedVersion, array $conversionRefs): array
    {
        $row = $this->rows[$requestId];
        $row['status'] = 'converted';
        $row['version'] = $expectedVersion + 1;
        $this->rows[$requestId] = $row + $conversionRefs;

        return $this->rows[$requestId];
    }

    public function search(string $companyId, ?string $query = null, ?string $status = null, int $limit = 25, ?string $after = null): array
    {
        return array_values($this->rows);
    }
}

final class InMemoryLeadRepo implements LeadRepository
{
    /** @param array<string, array<string, mixed>> $rows */
    public function __construct(private array $rows = []) {}

    /** @param array<string, mixed> $row */
    public function seed(array $row): void { $this->rows[(string) $row['id']] = $row; }
    public function findById(string $companyId, string $leadId): ?array { return $this->rows[$leadId] ?? null; }
    public function findForUpdate(string $companyId, string $leadId): ?array { return $this->rows[$leadId] ?? null; }

    public function create(array $attributes, OperationContext $ctx): array
    {
        $id = (string) ($attributes['id'] ?? UuidV7::generate());
        $this->rows[$id] = $attributes + ['id' => $id, 'version' => 1];

        return $this->rows[$id];
    }

    public function markConverted(string $companyId, string $leadId, int $expectedVersion, string $dealId, string $actorUserId): array
    {
        $row = $this->rows[$leadId];
        $row['status'] = 'converted';
        $row['converted_deal_id'] = $dealId;
        $row['version'] = $expectedVersion + 1;
        $this->rows[$leadId] = $row;

        return $row;
    }

    public function search(string $companyId, ?string $query = null, ?string $status = null, int $limit = 25, ?string $after = null): array
    {
        return array_values($this->rows);
    }
}

final class InMemoryDealRepo implements DealRepository
{
    /** @var list<DomainEvent> */
    public array $publishedEvents = [];

    /** @param array<string, array<string, mixed>> $rows */
    public function __construct(private array $rows = []) {}

    public function findById(string $companyId, string $dealId): ?array { return $this->rows[$dealId] ?? null; }
    public function findForUpdate(string $companyId, string $dealId): ?array { return $this->rows[$dealId] ?? null; }

    public function create(array $attributes, OperationContext $ctx): array
    {
        $id = (string) ($attributes['id'] ?? UuidV7::generate());
        $this->rows[$id] = $attributes + ['id' => $id, 'version' => 1];

        return $this->rows[$id];
    }

    public function saveWithVersion(string $companyId, string $dealId, int $expectedVersion, array $changes): array
    {
        $row = $this->rows[$dealId] ?? null;
        if ($row === null || (int) $row['version'] !== $expectedVersion) {
            throw new DomainProblem(\FlexChassis\Kernel\Problem\ProblemCategory::Conflict, 'sales.version_conflict', 'Version conflict.');
        }
        $row = array_merge($row, $changes, ['version' => $expectedVersion + 1]);
        $this->rows[$dealId] = $row;

        return $row;
    }

    public function saveStageTransition(string $companyId, string $dealId, int $expectedVersion, array $changes): array
    {
        return $this->saveWithVersion($companyId, $dealId, $expectedVersion, $changes);
    }

    public function saveQuoteSnapshot(array $snapshot): array { return $snapshot; }
    public function publishEvent(DomainEvent $event, OperationContext $ctx): void { $this->publishedEvents[] = $event; }
    public function search(string $companyId, ?string $query = null, ?string $pipelineId = null, ?string $stageId = null, int $limit = 25, ?string $after = null): array { return array_values($this->rows); }
    public function pipelineAnalytics(string $companyId, ?string $pipelineId = null): array { return ['total_deals' => count($this->rows), 'won_deals' => 0, 'total_amount_minor' => 0, 'currency' => 'RUB', 'stages' => []]; }
}

final class InMemoryCompanyRepo implements CompanyRepository
{
    /** @var array<string, array<string, mixed>> */
    private array $rows = [];
    /** @var array<string, string> */
    private array $index = [];

    public function findById(string $companyId, string $id): ?array { return $this->rows[$id] ?? null; }
    public function findForUpdate(string $companyId, string $id): ?array { return $this->rows[$id] ?? null; }

    public function upsertByIdentifier(string $accountId, string $companyId, string $ownerUserId, string $normalizedType, string $normalizedValue, array $attributes, OperationContext $ctx): array
    {
        $key = $accountId.':'.$normalizedType.':'.$normalizedValue;
        if (isset($this->index[$key])) {
            return ['record' => $this->rows[$this->index[$key]], 'created' => false];
        }
        $id = UuidV7::generate();
        $row = $attributes + ['id' => $id, 'company_id' => $companyId, 'owner_user_id' => $ownerUserId, 'version' => 1];
        $this->rows[$id] = $row;
        $this->index[$key] = $id;

        return ['record' => $row, 'created' => true];
    }

    public function saveWithVersion(string $companyId, string $id, int $expectedVersion, array $changes): array { return $this->rows[$id] ?? []; }
    public function search(string $companyId, string $query, int $limit = 25, ?string $after = null): array { return array_values($this->rows); }
}

final class InMemoryContactRepo implements ContactRepository
{
    /** @var array<string, string> */
    private array $index = [];

    /** @param array<string, array<string, mixed>> $rows */
    public function __construct(private array $rows = []) {}

    public function findById(string $companyId, string $id): ?array { return $this->rows[$id] ?? null; }
    public function findForUpdate(string $companyId, string $id): ?array { return $this->rows[$id] ?? null; }

    public function upsertByIdentifier(string $accountId, string $companyId, string $ownerUserId, string $normalizedType, string $normalizedValue, array $attributes, OperationContext $ctx): array
    {
        $key = $accountId.':'.$normalizedType.':'.$normalizedValue;
        if (isset($this->index[$key])) {
            return ['record' => $this->rows[$this->index[$key]], 'created' => false];
        }
        $id = UuidV7::generate();
        $row = $attributes + ['id' => $id, 'company_id' => $companyId, 'owner_user_id' => $ownerUserId, 'version' => 1];
        $this->rows[$id] = $row;
        $this->index[$key] = $id;

        return ['record' => $row, 'created' => true];
    }

    public function transferClientCompany(string $companyId, string $contactId, string $newClientCompanyId, int $expectedVersion): array
    {
        $row = $this->rows[$contactId];
        $row['client_company_id'] = $newClientCompanyId;
        $row['version'] = $expectedVersion + 1;
        $this->rows[$contactId] = $row;

        return $row;
    }

    public function search(string $companyId, string $query, int $limit = 25, ?string $after = null): array { return array_values($this->rows); }
}

final class SpyEntityRelationGateway implements EntityRelationGateway
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];

    public function linkRelation(string $companyId, string $sourceType, string $sourceId, string $targetType, string $targetId, string $relationKind, array $metadata, OperationContext $ctx): array
    {
        $this->calls[] = [
            'companyId' => $companyId,
            'sourceType' => $sourceType,
            'sourceId' => $sourceId,
            'targetType' => $targetType,
            'targetId' => $targetId,
            'relationKind' => $relationKind,
            'metadata' => $metadata,
        ];

        return ['dispatched_via' => 'wire', 'relation_kind' => $relationKind, 'changed' => true];
    }
}
