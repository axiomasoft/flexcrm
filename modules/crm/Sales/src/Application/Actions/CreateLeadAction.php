<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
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

final readonly class CreateLeadInput
{
    public function __construct(
        public string $title,
        public ?string $pipelineId = null,
        public ?string $stageId = null,
        public ?string $clientCompanyId = null,
        public ?string $contactId = null,
        public int $estimatedAmountMinor = 0,
        public string $currency = 'RUB',
    ) {}
}

final readonly class CreateLeadOutput
{
    public function __construct(
        public string $leadId,
        public string $pipelineId,
        public string $stageId,
        public string $status,
        public int $version,
    ) {}
}

#[Operation(
    id: 'sales.leads.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Create a Sales lead.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/leads', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/sales/leads/create', allowedCallers: ['crm', 'ai', 'messenger'], mutation: true)]
#[ExposeMcp(
    name: 'sales_create_lead',
    description: 'Create a new Sales lead.',
)]
#[RequiresPermission(permissionKey: 'sales.lead.create')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class CreateLeadAction
{
    public function __construct(
        private LeadRepository $leads,
        private PipelineRepository $pipelines,
    ) {}

    #[\NoDiscard]
    public function execute(CreateLeadInput $input, OperationContext $ctx): CreateLeadOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Creating a lead requires an active company scope.',
        );

        if (trim($input->title) === '' || $input->estimatedAmountMinor < 0) {
            throw SalesProblems::invalidInput('Lead title must be non-empty and amount non-negative.');
        }

        $pipeline = $input->pipelineId !== null
            ? $this->pipelines->findPipelineById($companyId, $input->pipelineId)
            : $this->pipelines->findDefaultPipeline($companyId);
        if ($pipeline === null) {
            throw SalesProblems::fromCode('pipeline_not_found', 404, 'Sales pipeline not found.');
        }

        $pipelineId = (string) $pipeline['id'];
        $stageId = $input->stageId;
        if ($stageId === null) {
            $openStage = $this->pipelines->findStageBySemantics($companyId, $pipelineId, 'open');
            $stageId = $openStage !== null ? (string) $openStage['id'] : $pipelineId;
        }

        $row = $this->leads->create([
            'id' => UuidV7::generate(),
            'company_id' => $companyId,
            'pipeline_id' => $pipelineId,
            'stage_id' => $stageId,
            'client_company_id' => $input->clientCompanyId,
            'contact_id' => $input->contactId,
            'owner_user_id' => $ctx->actorUserId->value,
            'dept_path' => $ctx->orgScopeLtree ?? 'root',
            'title' => trim($input->title),
            'status' => 'open',
            'estimated_amount_minor' => $input->estimatedAmountMinor,
            'currency' => $input->currency,
        ], $ctx);

        return new CreateLeadOutput(
            leadId: (string) $row['id'],
            pipelineId: (string) $row['pipeline_id'],
            stageId: (string) $row['stage_id'],
            status: (string) $row['status'],
            version: (int) ($row['version'] ?? 1),
        );
    }
}
