<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\PersonnelCasePreviewInput;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

#[Operation(
    id: 'workflows.signing.personnel.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false,
    summary: 'Create a personnel signing batch from a closed audience snapshot',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/signing/personnel-cases', successStatus: 202)]
#[RequiresPermission('workflows.signing.personnel.manage')]
#[RequiresEntitlement(featureKey: 'tasks.dynamic_workflows')]
final readonly class PreparePersonnelCaseAction
{
    public function __construct(
        private AccessPipeline $access,
        private PreparePersonnelCaseRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(PreparePersonnelCaseInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($ctx->idempotencyKey === null || $ctx->idempotencyKey === '') {
            throw WorkflowsProblems::fromCode('idempotency_key_required', 400, 'Idempotency-Key header is required.');
        }

        $grant = $this->access->prepare(
            permission: 'workflows.signing.personnel.manage',
            fields: ['snapshotRef', 'templateRevision', 'routeVersion', 'confirmed', 'legalEntityRef', 'dueAt', 'employeeIds'],
            feature: 'tasks.dynamic_workflows',
            input: $in->canonicalPayload(),
        );

        /** @var array{state: string, batchRef: string, operationId: string, statusUrl: string} $batch */
        $batch = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->createBatch(
                db: $db,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                idempotencyKey: $ctx->idempotencyKey,
                input: $in,
            ),
        );

        return new WorkflowPayloadOutput($batch);
    }

    #[\NoDiscard]
    public function preview(PersonnelCasePreviewInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        $grant = $this->access->prepare(
            permission: 'workflows.signing.personnel.preview',
            fields: ['legalEntityRef', 'effectiveAt', 'departmentIds', 'templateRevision', 'routeVersion', 'dueAt'],
            feature: 'tasks.dynamic_workflows',
            input: $in->canonicalPayload(),
        );

        $preview = $this->repository->previewAudience(
            companyId: $grant->companyId,
            input: $in,
            eligibleEmployeeIds: [],
        );

        return new WorkflowPayloadOutput([
            'eligibleCount' => $preview['eligibleCount'],
            'snapshotRef' => $preview['snapshotRef'],
        ]);
    }
}
