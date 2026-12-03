<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldFlsPolicyRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessRecordRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\SmartProcessRecord;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\SmartProcessType;
use FlexCrm\Modules\SmartProcesses\Domain\Services\StageGateFlsConflictValidator;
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

/**
 * Transitions a smart-process record to a new stage after verifying:
 * - Stage existence & ownership on the process type
 * - Role transition permission (`allowed_role_ids`)
 * - FLS non-conflict & required gate fields (`stage_gate_rules.required_fields`)
 * - Optimistic concurrency control (`version`)
 */
#[Operation(
    id: 'smart_process.records.move_stage',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Move a smart-process record to a target stage with stage-gate and FLS checks.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/smart-processes/{typeSlug}/records/{recordId}/move-stage')]
#[ExposeWire(path: '/internal/v1/smart-process/records/move-stage', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sp_move_stage',
    description: 'Transition a smart-process record to a target stage after stage-gate and FLS validation (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresPermission('smart_process.record.move_stage')]
#[RequiresEntitlement(featureKey: 'smart_process.core.enabled', appSlot: 'plan:base')]
final readonly class MoveSmartRecordStageAction
{
    public function __construct(
        private SmartProcessTypeRepository $types,
        private SmartProcessRecordRepository $records,
        private CustomFieldFlsPolicyRepository $flsPolicies,
        private StageGateFlsConflictValidator $conflictValidator = new StageGateFlsConflictValidator(),
    ) {}

    #[\NoDiscard]
    public function execute(MoveSmartRecordStageInput $input, OperationContext $ctx): MoveSmartRecordStageOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Moving a smart-process stage requires an active company.',
        );

        $typeRow = $this->types->findBySlug($companyId, $input->typeSlug);
        if ($typeRow === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'smart_process.type_not_found',
                detail: sprintf('Smart process type "%s" was not found.', $input->typeSlug),
            );
        }
        $type = SmartProcessType::fromRow($typeRow);

        $recordRow = $this->records->findById($companyId, $type->id, $input->recordId);
        if ($recordRow === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'smart_process.record_not_found',
                detail: sprintf('Smart process record "%s" was not found.', $input->recordId),
            );
        }
        $record = SmartProcessRecord::fromRow($recordRow);

        $stageRow = $this->types->findStageById($companyId, $input->targetStageId);
        if ($stageRow === null || $stageRow['process_type_id'] !== $type->id) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'smart_process.stage_not_found',
                detail: sprintf('Target stage "%s" was not found on "%s".', $input->targetStageId, $type->entityTypeKey),
            );
        }

        $rules = $stageRow['stage_gate_rules'];
        $allowedRoles = $rules['allowed_role_ids'] ?? null;
        if (is_array($allowedRoles) && $allowedRoles !== []) {
            $activeRole = $ctx->activeRoleId?->value;
            if ($activeRole === null || ! in_array($activeRole, $allowedRoles, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'smart_process.stage_transition_forbidden',
                    detail: sprintf('Active role is not permitted to transition into stage "%s".', $stageRow['code']),
                );
            }
        }

        if ($ctx->activeRoleId !== null) {
            $roleFls = $this->flsPolicies->listForEntityAndRole($companyId, $type->entityTypeKey, $ctx->activeRoleId->value);
            $this->conflictValidator->assertNoConflicts([
                [
                    'stage_id' => $stageRow['id'],
                    'code' => $stageRow['code'],
                    'stage_gate_rules' => $rules,
                ],
            ], $roleFls);
        }

        $requiredFields = $rules['required_fields'] ?? [];
        if (is_array($requiredFields)) {
            $missing = [];
            foreach ($requiredFields as $fieldUid) {
                if (! is_string($fieldUid) || $fieldUid === '') {
                    continue;
                }
                $val = $record->customFields[$fieldUid] ?? null;
                if ($val === null || $val === '' || $val === []) {
                    $missing[] = $fieldUid;
                }
            }
            if ($missing !== []) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.stage_gate_required_fields_missing',
                    detail: sprintf(
                        'Cannot enter stage "%s": missing required custom fields (%s).',
                        $stageRow['code'],
                        implode(', ', $missing),
                    ),
                    context: ['missing_fields' => $missing],
                );
            }
        }

        $updatedRow = $this->records->updateStage(
            companyId: $companyId,
            recordId: $record->id,
            expectedVersion: $input->expectedVersion,
            stageId: $stageRow['id'],
            pipelineId: $input->targetPipelineId ?? $stageRow['pipeline_id'] ?? $record->pipelineId,
        );
        if ($updatedRow === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'smart_process.version_conflict',
                detail: sprintf('Version conflict while moving record "%s" to stage "%s".', $record->id, $stageRow['code']),
            );
        }
        $updated = SmartProcessRecord::fromRow($updatedRow);

        return new MoveSmartRecordStageOutput(
            recordId: $updated->id,
            entityTypeKey: $type->entityTypeKey,
            previousStageId: $record->stageId,
            currentStageId: $updated->stageId ?? $stageRow['id'],
            pipelineId: $updated->pipelineId,
            version: $updated->version,
        );
    }
}
