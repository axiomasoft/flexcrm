<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\PersonnelCasePreviewInput;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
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
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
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
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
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
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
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
