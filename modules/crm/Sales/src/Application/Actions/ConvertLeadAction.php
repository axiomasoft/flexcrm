<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
use FlexCrm\Modules\Sales\Domain\Entities\Lead;
use FlexCrm\Modules\Sales\Domain\Enums\DealClosingStatus;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ConvertLeadInput
{
    public function __construct(
        #[FromRoute]
        public string $leadId,
        public int $expectedVersion,
        public ?string $pipelineId = null,
        public ?string $targetStageId = null,
        public ?string $dealTitle = null,
        public ?int $amountMinor = null,
        public ?string $amountCurrency = null,
    ) {}
}

final readonly class ConvertLeadOutput
{
    public function __construct(
        public string $leadId,
        public string $dealId,
        public string $pipelineId,
        public string $stageId,
        public int $leadVersion,
        public int $dealVersion,
    ) {}
}

#[Operation(
    id: 'sales.leads.convert',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Convert a Sales lead into a Deal under HITL ConfirmationGate.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/leads/{leadId}/convert')]
#[ExposeWire(path: '/internal/v1/sales/leads/convert', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sales_convert_lead',
    description: 'Convert an open Sales lead into a deal (requires HITL ConfirmationGate).',
)]
#[RequiresPermission(permissionKey: 'sales.lead.convert', resourceParam: 'leadId')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class ConvertLeadAction
{
    public function __construct(
        private LeadRepository $leads,
        private DealRepository $deals,
        private PipelineRepository $pipelines,
    ) {}

    #[\NoDiscard]
    public function execute(ConvertLeadInput $input, OperationContext $ctx): ConvertLeadOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Converting a lead requires an active company scope.',
        );

        $rawLead = $this->leads->findForUpdate($companyId, $input->leadId)
            ?? throw SalesProblems::fromCode('lead_not_found', 404, 'Sales lead not found.');
        $lead = Lead::fromRecord($rawLead);

        if ($lead->version !== $input->expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'sales.version_conflict',
                detail: 'Lead was modified concurrently; reload and retry.',
                context: ['lead_id' => $input->leadId, 'expected_version' => $input->expectedVersion],
            );
        }

        if ($lead->status !== 'open') {
            throw SalesProblems::fromCode('lead_already_converted', 409, 'Only an open lead can be converted to a deal.');
        }

        $targetPipelineId = $input->pipelineId ?? $lead->pipelineId;
        $stageId = $input->targetStageId;
        if ($stageId === null) {
            $openStage = $this->pipelines->findStageBySemantics($companyId, $targetPipelineId, DealClosingStatus::Open->value);
            $stageId = $openStage !== null ? (string) $openStage['id'] : $lead->stageId;
        }

        $dealRow = $this->deals->create([
            'id' => UuidV7::generate(),
            'company_id' => $companyId,
            'pipeline_id' => $targetPipelineId,
            'stage_id' => $stageId,
            'source_lead_id' => $lead->id,
            'client_company_id' => $lead->clientCompanyId,
            'owner_user_id' => $ctx->actorUserId->value,
            'dept_path' => $lead->deptPath,
            'title' => $input->dealTitle !== null && trim($input->dealTitle) !== '' ? trim($input->dealTitle) : $lead->title,
            'status' => DealClosingStatus::Open->value,
            'amount_minor' => max(0, $input->amountMinor ?? $lead->estimatedAmountMinor),
            'amount_currency' => $input->amountCurrency ?? $lead->currency,
        ], $ctx);
        $dealId = (string) $dealRow['id'];

        $convertedLead = $this->leads->markConverted($companyId, $lead->id, $input->expectedVersion, $dealId, $ctx->actorUserId->value);

        return new ConvertLeadOutput(
            leadId: $lead->id,
            dealId: $dealId,
            pipelineId: $targetPipelineId,
            stageId: $stageId,
            leadVersion: (int) ($convertedLead['version'] ?? ($lead->version + 1)),
            dealVersion: (int) ($dealRow['version'] ?? 1),
        );
    }
}
