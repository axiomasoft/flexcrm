<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class ReadPersonnelBatchInput
{
    public function __construct(public string $batch)
    {
        PreparePersonnelCaseInput::assertUuid($batch, 'batch');
    }
}

#[Operation(
    id: 'workflows.signing.personnel.batch_status',
    mutation: false,
    transactional: false,
    summary: 'Read personnel batch preparation status and aggregate counts',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/signing/personnel-batches/{batch}', successStatus: 200)]
#[RequiresPermission('workflows.signing.personnel.manage')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
final readonly class ReadPersonnelBatchQuery
{
    public function __construct(
        private AccessPipeline $access,
        private PreparePersonnelCaseRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(ReadPersonnelBatchInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        $grant = $this->access->prepare(
            permission: 'workflows.signing.personnel.manage',
            fields: ['batch'],
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
            input: ['batch' => strtolower($in->batch)],
        );

        $status = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->readBatch(
                db: $db,
                companyId: $grant->companyId,
                batchId: $in->batch,
            ),
        );

        return new WorkflowPayloadOutput($status);
    }
}
