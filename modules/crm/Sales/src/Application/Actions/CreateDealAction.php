<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
use FlexCrm\Modules\Sales\Domain\Enums\DealClosingStatus;
use FlexCrm\Modules\Sales\Domain\Enums\LeadMode;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class CreateDealInput
{
    public function __construct(
        public string $title,
        public ?string $pipelineId = null,
        public ?string $stageId = null,
        public ?string $sourceLeadId = null,
        public ?string $clientCompanyId = null,
        public int $amountMinor = 0,
        public string $amountCurrency = 'RUB',
    ) {}
}

final readonly class CreateDealOutput
{
    public function __construct(
        public string $dealId,
        public string $pipelineId,
        public string $stageId,
        public string $status,
        public int $amountMinor,
        public string $amountCurrency,
        public int $version,
    ) {}
}

#[Operation(
    id: 'sales.deals.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Create a Sales deal while enforcing pipeline lead_mode=mandatory.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/deals', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/sales/deals/create', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sales_create_deal',
    description: 'Create a new Sales deal (enforces sales.pipeline.lead_mode).',
)]
#[RequiresPermission(permissionKey: 'sales.deal.create')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class CreateDealAction
{
    public function __construct(
        private DealRepository $deals,
        private PipelineRepository $pipelines,
    ) {}

    #[\NoDiscard]
    public function execute(CreateDealInput $input, OperationContext $ctx): CreateDealOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Creating a deal requires an active company scope.',
        );

        if (trim($input->title) === '' || $input->amountMinor < 0) {
            throw SalesProblems::invalidInput('Deal title must be non-empty and amount_minor must be >= 0.');
        }

        $pipeline = $input->pipelineId !== null
            ? $this->pipelines->findPipelineById($companyId, $input->pipelineId)
            : $this->pipelines->findDefaultPipeline($companyId);
        if ($pipeline === null) {
            throw SalesProblems::fromCode('pipeline_not_found', 404, 'Sales pipeline not found.');
        }

        $pipelineId = (string) $pipeline['id'];
        $leadMode = LeadMode::from($this->pipelines->resolveLeadMode($companyId, $pipelineId));
        if ($leadMode->requiresLeadConversionForDeal() && ($input->sourceLeadId === null || trim($input->sourceLeadId) === '')) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sales.lead_conversion_required',
                detail: 'Direct deal creation is forbidden when sales.pipeline.lead_mode=mandatory; convert a lead first.',
                context: ['pipeline_id' => $pipelineId],
            );
        }

        $stageId = $input->stageId;
        if ($stageId === null) {
            $openStage = $this->pipelines->findStageBySemantics($companyId, $pipelineId, DealClosingStatus::Open->value);
            $stageId = $openStage !== null ? (string) $openStage['id'] : $pipelineId;
        }

        $row = $this->deals->create([
            'id' => UuidV7::generate(),
            'company_id' => $companyId,
            'pipeline_id' => $pipelineId,
            'stage_id' => $stageId,
            'source_lead_id' => $input->sourceLeadId,
            'client_company_id' => $input->clientCompanyId,
            'owner_user_id' => $ctx->actorUserId->value,
            'dept_path' => $ctx->orgScopeLtree ?? 'root',
            'title' => trim($input->title),
            'status' => DealClosingStatus::Open->value,
            'amount_minor' => $input->amountMinor,
            'amount_currency' => $input->amountCurrency,
        ], $ctx);

        return new CreateDealOutput(
            dealId: (string) $row['id'],
            pipelineId: (string) $row['pipeline_id'],
            stageId: (string) $row['stage_id'],
            status: (string) ($row['status'] ?? DealClosingStatus::Open->value),
            amountMinor: (int) ($row['amount_minor'] ?? $input->amountMinor),
            amountCurrency: (string) ($row['amount_currency'] ?? $input->amountCurrency),
            version: (int) ($row['version'] ?? 1),
        );
    }
}
