<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class ReadPersonnelCaseInput
{
    public function __construct(public string $id)
    {
        PreparePersonnelCaseInput::assertUuid($id, 'id');
    }
}

#[Operation(
    id: 'workflows.signing.personnel.read',
    mutation: false,
    transactional: false,
    summary: 'Read a single personnel signing case with personal ACL and allowed actions',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/signing/personnel-cases/{id}', successStatus: 200)]
#[RequiresPermission('workflows.signing.personnel.view')]
#[RequiresEntitlement(featureKey: 'tasks.dynamic_workflows')]
final readonly class ReadPersonnelCaseQuery
{
    public function __construct(
        private AccessPipeline $access,
        private PreparePersonnelCaseRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(ReadPersonnelCaseInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        $grant = $this->access->prepare(
            permission: 'workflows.signing.personnel.view',
            fields: ['id'],
            feature: 'tasks.dynamic_workflows',
            input: ['id' => strtolower($in->id)],
        );

        $case = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->readCase(
                db: $db,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                caseId: $in->id,
                canManageBatch: false,
            ),
        );

        return new WorkflowPayloadOutput($case);
    }
}
