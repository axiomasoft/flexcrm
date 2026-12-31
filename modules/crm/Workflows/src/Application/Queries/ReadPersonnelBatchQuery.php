<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;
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
#[RequiresEntitlement(featureKey: 'tasks.dynamic_workflows')]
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
            feature: 'tasks.dynamic_workflows',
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
