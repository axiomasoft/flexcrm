<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Application\Services\CustomFieldIndexSynchronizer;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessRecordRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\SmartProcessType;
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
 * Deletes a smart-process record and synchronously purges its sidecar index, unique hash,
 * and entity-reference entries inside the same PostgreSQL transaction.
 */
#[Operation(
    id: 'smart_process.records.delete',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Delete a smart-process record and purge its sidecar index rows.',
)]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/smart-processes/{typeSlug}/records/{recordId}')]
#[ExposeWire(path: '/internal/v1/smart-process/records/delete', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sp_delete_record',
    description: 'Delete a smart-process record and clean up its sidecar indexes (destructive, requires confirmation).',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresPermission('smart_process.record.delete')]
#[RequiresEntitlement(featureKey: 'smart_process.core.enabled', appSlot: 'plan:base')]
final readonly class DeleteSmartRecordAction
{
    public function __construct(
        private SmartProcessTypeRepository $types,
        private SmartProcessRecordRepository $records,
        private CustomFieldIndexSynchronizer $synchronizer,
    ) {}

    #[\NoDiscard]
    public function execute(DeleteSmartRecordInput $input, OperationContext $ctx): DeleteSmartRecordOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Deleting a smart-process record requires an active company.',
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

        $deleted = $this->records->delete($companyId, $type->id, $input->recordId);
        if ($deleted) {
            $this->synchronizer->purgeForRecord($companyId, $type->entityTypeKey, $input->recordId);
        }

        return new DeleteSmartRecordOutput(
            recordId: $input->recordId,
            entityTypeKey: $type->entityTypeKey,
            deleted: $deleted,
        );
    }
}
