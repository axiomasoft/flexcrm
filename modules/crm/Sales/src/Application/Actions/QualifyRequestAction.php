<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\CompanyRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\ContactRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRequestRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
use FlexCrm\Modules\Sales\Domain\Entities\LeadRequest;
use FlexCrm\Modules\Sales\Domain\Enums\DealClosingStatus;
use FlexCrm\Modules\Sales\Domain\Enums\LeadMode;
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

final readonly class QualifyRequestInput
{
    public function __construct(
        #[FromRoute]
        public string $requestId,
        public int $expectedVersion,
        public ?string $pipelineId = null,
        public ?string $targetStageId = null,
        public bool $directToDeal = false,
        public int $amountMinor = 0,
        public string $amountCurrency = 'RUB',
    ) {}
}

final readonly class QualifyRequestOutput
{
    public function __construct(
        public string $requestId,
        public string $qualifiedKind,
        public string $qualifiedEntityId,
        public ?string $companyRecordId = null,
        public ?string $contactRecordId = null,
        public int $requestVersion = 1,
    ) {}
}

#[Operation(
    id: 'sales.requests.qualify',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Qualify an inbound request into a Lead or directly into a Deal respecting sales.pipeline.lead_mode.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/requests/{requestId}/qualify')]
#[ExposeWire(path: '/internal/v1/sales/requests/qualify', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sales_qualify_request',
    description: 'Qualify a Sales request into a lead or directly into a deal according to pipeline lead_mode.',
)]
#[RequiresPermission(permissionKey: 'sales.request.edit', resourceParam: 'requestId')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class QualifyRequestAction
{
    public function __construct(
        private LeadRequestRepository $requests,
        private PipelineRepository $pipelines,
        private LeadRepository $leads,
        private DealRepository $deals,
        private CompanyRepository $companies,
        private ContactRepository $contacts,
    ) {}

    #[\NoDiscard]
    public function execute(QualifyRequestInput $input, OperationContext $ctx): QualifyRequestOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Qualifying a request requires an active company scope.',
        );

        $raw = $this->requests->findForUpdate($companyId, $input->requestId)
            ?? throw SalesProblems::fromCode('request_not_found', 404, 'Sales request not found.');
        $request = LeadRequest::fromRecord($raw);

        if ($request->version !== $input->expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'sales.version_conflict',
                detail: 'Request was modified concurrently; reload and retry.',
                context: ['request_id' => $input->requestId, 'expected_version' => $input->expectedVersion],
            );
        }

        if ($request->status === 'converted') {
            throw SalesProblems::fromCode('request_already_converted', 409, 'Request is already qualified.');
        }

        $targetPipelineId = $input->pipelineId ?? $request->pipelineId;
        $leadMode = LeadMode::from($this->pipelines->resolveLeadMode($companyId, $targetPipelineId));

        if ($leadMode === LeadMode::Mandatory && $input->directToDeal) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'sales.lead_conversion_required',
                detail: 'Pipeline lead_mode=mandatory requires qualifying requests into a lead first.',
            );
        }

        $createDealDirectly = $leadMode === LeadMode::Disabled
            || ($leadMode === LeadMode::Optional && $input->directToDeal);

        $resolvedClientCompanyId = $this->maybeUpsertCompany($ctx->accountId->value, $companyId, $request, $ctx);
        $resolvedContactId = $this->maybeUpsertContact($ctx->accountId->value, $companyId, $request, $resolvedClientCompanyId, $ctx);

        $stageId = $input->targetStageId;
        if ($stageId === null) {
            $stage = $this->pipelines->findStageBySemantics($companyId, $targetPipelineId, DealClosingStatus::Open->value);
            $stageId = $stage !== null ? (string) $stage['id'] : $request->stageId;
        }

        if ($createDealDirectly) {
            $dealRow = $this->deals->create([
                'id' => UuidV7::generate(),
                'company_id' => $companyId,
                'pipeline_id' => $targetPipelineId,
                'stage_id' => $stageId,
                'owner_user_id' => $ctx->actorUserId->value,
                'dept_path' => $ctx->orgScopeLtree ?? 'root',
                'title' => $request->title,
                'status' => DealClosingStatus::Open->value,
                'client_company_id' => $resolvedClientCompanyId,
                'amount_minor' => max(0, $input->amountMinor),
                'amount_currency' => $input->amountCurrency,
            ], $ctx);
            $dealId = (string) $dealRow['id'];
            $updatedReq = $this->requests->markQualified($companyId, $request->id, $input->expectedVersion, [
                'converted_company_id' => $resolvedClientCompanyId,
                'converted_contact_id' => $resolvedContactId,
                'converted_deal_id' => $dealId,
                'converted_by' => $ctx->actorUserId->value,
            ]);

            return new QualifyRequestOutput(
                requestId: $request->id,
                qualifiedKind: 'deal',
                qualifiedEntityId: $dealId,
                companyRecordId: $resolvedClientCompanyId,
                contactRecordId: $resolvedContactId,
                requestVersion: (int) ($updatedReq['version'] ?? ($request->version + 1)),
            );
        }

        $leadRow = $this->leads->create([
            'id' => UuidV7::generate(),
            'company_id' => $companyId,
            'pipeline_id' => $targetPipelineId,
            'stage_id' => $stageId,
            'source_request_id' => $request->id,
            'client_company_id' => $resolvedClientCompanyId,
            'contact_id' => $resolvedContactId,
            'owner_user_id' => $ctx->actorUserId->value,
            'dept_path' => $ctx->orgScopeLtree ?? 'root',
            'title' => $request->title,
            'status' => 'open',
            'estimated_amount_minor' => max(0, $input->amountMinor),
            'currency' => $input->amountCurrency,
        ], $ctx);
        $leadId = (string) $leadRow['id'];
        $updatedReq = $this->requests->markQualified($companyId, $request->id, $input->expectedVersion, [
            'converted_company_id' => $resolvedClientCompanyId,
            'converted_contact_id' => $resolvedContactId,
            'converted_lead_id' => $leadId,
            'converted_by' => $ctx->actorUserId->value,
        ]);

        return new QualifyRequestOutput(
            requestId: $request->id,
            qualifiedKind: 'lead',
            qualifiedEntityId: $leadId,
            companyRecordId: $resolvedClientCompanyId,
            contactRecordId: $resolvedContactId,
            requestVersion: (int) ($updatedReq['version'] ?? ($request->version + 1)),
        );
    }

    private function maybeUpsertCompany(string $accountId, string $companyId, LeadRequest $request, OperationContext $ctx): ?string
    {
        $inn = isset($request->companyPayload['inn']) && is_string($request->companyPayload['inn'])
            ? trim($request->companyPayload['inn'])
            : '';
        $title = isset($request->companyPayload['title']) && is_string($request->companyPayload['title'])
            ? trim($request->companyPayload['title'])
            : '';

        if ($inn === '' || $title === '') {
            return null;
        }

        $res = $this->companies->upsertByIdentifier(
            accountId: $accountId,
            companyId: $companyId,
            ownerUserId: $ctx->actorUserId->value,
            normalizedType: 'inn',
            normalizedValue: $inn,
            attributes: [
                'title' => $title,
                'inn' => $inn,
                'dept_path' => $ctx->orgScopeLtree ?? 'root',
            ],
            ctx: $ctx,
        );

        return (string) $res['record']['id'];
    }

    private function maybeUpsertContact(
        string $accountId,
        string $companyId,
        LeadRequest $request,
        ?string $clientCompanyId,
        OperationContext $ctx,
    ): ?string {
        $email = isset($request->contactPayload['email']) && is_string($request->contactPayload['email'])
            ? trim($request->contactPayload['email'])
            : '';
        $phone = isset($request->contactPayload['phone']) && is_string($request->contactPayload['phone'])
            ? trim($request->contactPayload['phone'])
            : '';
        $fullName = isset($request->contactPayload['full_name']) && is_string($request->contactPayload['full_name'])
            ? trim($request->contactPayload['full_name'])
            : '';

        if ($fullName === '' || ($email === '' && $phone === '')) {
            return null;
        }

        $type = $email !== '' ? 'email' : 'phone';
        $value = $email !== '' ? strtolower($email) : $phone;

        $res = $this->contacts->upsertByIdentifier(
            accountId: $accountId,
            companyId: $companyId,
            ownerUserId: $ctx->actorUserId->value,
            normalizedType: $type,
            normalizedValue: $value,
            attributes: [
                'full_name' => $fullName,
                'email_norm' => $email !== '' ? strtolower($email) : null,
                'phone_e164' => $phone !== '' ? $phone : null,
                'client_company_id' => $clientCompanyId,
                'dept_path' => $ctx->orgScopeLtree ?? 'root',
            ],
            ctx: $ctx,
        );

        return (string) $res['record']['id'];
    }
}
