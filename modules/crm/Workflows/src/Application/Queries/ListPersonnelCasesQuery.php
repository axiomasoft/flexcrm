<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class ListPersonnelCasesInput
{
    public function __construct(
        public string $scope = 'own',
        public ?string $batchRef = null,
        public ?string $status = null,
        public ?string $cursor = null,
        public int $limit = 25,
    ) {
        if (!in_array($scope, ['own', 'batch'], true)) {
            throw WorkflowsProblems::fromCode('invalid_scope', 422, 'scope must be own or batch.');
        }
        if ($batchRef !== null) {
            PreparePersonnelCaseInput::assertUuid($batchRef, 'batchRef');
        }
        if ($limit < 1 || $limit > 100) {
            throw WorkflowsProblems::fromCode('invalid_limit', 422, 'limit must be between 1 and 100.');
        }
    }
}

#[Operation(
    id: 'workflows.signing.personnel.list',
    mutation: false,
    transactional: false,
    summary: 'List personnel signing cases for own inbox or authorized HR batch',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/signing/personnel-cases', successStatus: 200)]
#[RequiresPermission('workflows.signing.personnel.view')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
final readonly class ListPersonnelCasesQuery
{
    public function __construct(
        private AccessPipeline $access,
        private PreparePersonnelCaseRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(ListPersonnelCasesInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        $permission = $in->scope === 'batch' ? 'workflows.signing.personnel.manage' : 'workflows.signing.personnel.view';
        $grant = $this->access->prepare(
            permission: $permission,
            fields: ['scope', 'batchRef', 'status', 'cursor', 'limit'],
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
            input: array_filter([
                'batchRef' => $in->batchRef !== null ? strtolower($in->batchRef) : null,
                'limit' => $in->limit,
                'scope' => $in->scope,
                'status' => $in->status,
            ], static fn (mixed $v): bool => $v !== null),
        );

        $page = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->listCases(
                db: $db,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                scope: $in->scope,
                batchRef: $in->batchRef,
                status: $in->status,
                limit: $in->limit,
            ),
        );

        return new WorkflowPayloadOutput($page);
    }
}
