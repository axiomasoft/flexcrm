<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRequestRepository;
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

final readonly class CreateRequestInput
{
    public function __construct(
        public string $title,
        public ?string $pipelineId = null,
        public ?string $sourceChannel = null,
        public ?string $contactName = null,
        public ?string $contactEmail = null,
        public ?string $contactPhone = null,
        public ?string $companyTitle = null,
        public ?string $companyInn = null,
    ) {}
}

final readonly class CreateRequestOutput
{
    public function __construct(
        public string $requestId,
        public string $pipelineId,
        public string $stageId,
        public string $status,
        public int $version,
    ) {}
}

#[Operation(
    id: 'sales.requests.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Create an inbound Sales triage request.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/requests', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/sales/requests/create', allowedCallers: ['crm', 'ai', 'messenger'], mutation: true)]
#[ExposeMcp(
    name: 'sales_create_request',
    description: 'Create an inbound triage request in Sales.',
)]
#[RequiresPermission(permissionKey: 'sales.request.create')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class CreateRequestAction
{
    public function __construct(
        private LeadRequestRepository $requests,
        private PipelineRepository $pipelines,
    ) {}

    #[\NoDiscard]
    public function execute(CreateRequestInput $input, OperationContext $ctx): CreateRequestOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Creating a request requires an active company scope.',
        );

        if (trim($input->title) === '') {
            throw SalesProblems::invalidInput('Request title must not be empty.');
        }

        $pipeline = $input->pipelineId !== null
            ? $this->pipelines->findPipelineById($companyId, $input->pipelineId)
            : $this->pipelines->findDefaultPipeline($companyId);
        if ($pipeline === null) {
            throw SalesProblems::fromCode('pipeline_not_found', 404, 'Sales pipeline not found.');
        }

        $pipelineId = (string) $pipeline['id'];
        $openStage = $this->pipelines->findStageBySemantics($companyId, $pipelineId, 'open');
        $stageId = $openStage !== null ? (string) $openStage['id'] : $pipelineId;

        $row = $this->requests->create([
            'id' => UuidV7::generate(),
            'company_id' => $companyId,
            'pipeline_id' => $pipelineId,
            'stage_id' => $stageId,
            'owner_user_id' => $ctx->actorUserId->value,
            'title' => trim($input->title),
            'status' => 'new',
            'source_channel' => $input->sourceChannel,
            'contact_payload' => array_filter([
                'full_name' => $input->contactName,
                'email' => $input->contactEmail,
                'phone' => $input->contactPhone,
            ], static fn (mixed $v): bool => $v !== null),
            'company_payload' => array_filter([
                'title' => $input->companyTitle,
                'inn' => $input->companyInn,
            ], static fn (mixed $v): bool => $v !== null),
        ], $ctx);

        return new CreateRequestOutput(
            requestId: (string) $row['id'],
            pipelineId: (string) $row['pipeline_id'],
            stageId: (string) $row['stage_id'],
            status: (string) $row['status'],
            version: (int) ($row['version'] ?? 1),
        );
    }
}
