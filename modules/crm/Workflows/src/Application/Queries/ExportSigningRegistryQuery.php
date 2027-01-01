<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\SigningRegisterRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class ExportSigningRegistryInput
{
    private const array ALLOWED_SCOPES = ['own', 'department', 'all'];
    private const array ALLOWED_REGISTRATIONS = ['registered', 'unregistered'];

    public string $scope;
    public string $registration;
    /** @var list<string> */
    public array $columns;
    /** @var array<string, mixed> */
    public array $filters;

    /**
     * @param list<string>|string $columns
     * @param array<string, mixed> $filters
     */
    public function __construct(
        string $scope = 'own',
        array|string $columns = ['series', 'registrationNumber'],
        string $registration = 'registered',
        array $filters = [],
    ) {
        if (!in_array($scope, self::ALLOWED_SCOPES, true)) {
            throw WorkflowsProblems::fromCode('invalid_signing_export_input', 422, 'scope must be own, department, or all.');
        }
        if (!in_array($registration, self::ALLOWED_REGISTRATIONS, true)) {
            throw WorkflowsProblems::fromCode('invalid_signing_export_input', 422, 'registration must be registered or unregistered.');
        }

        $colList = is_string($columns) ? array_filter(array_map('trim', explode(',', $columns))) : $columns;
        if ($colList === []) {
            throw WorkflowsProblems::fromCode('invalid_signing_export_input', 422, 'At least one export column is required.');
        }

        foreach ($colList as $col) {
            if (!in_array($col, SigningRegisterRepository::ALLOWED_EXPORT_COLUMNS, true)) {
                throw WorkflowsProblems::fromCode(
                    'forbidden_signing_export_column',
                    422,
                    sprintf('Column "%s" is not allowed in signing registry export.', $col),
                );
            }
        }

        $this->scope = $scope;
        $this->registration = $registration;
        $this->columns = array_values($colList);
        $this->filters = $filters;
    }
}

#[Operation(
    id: 'workflows.signing.registry.export',
    mutation: false,
    transactional: false,
    summary: 'Export authorized signing registry rows as CSV without exposing files or evidence receipts',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/signing/registry/export', successStatus: 200)]
#[RequiresPermission('workflows.signing.registry.export')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
final readonly class ExportSigningRegistryQuery
{
    public function __construct(
        private AccessPipeline $access,
        private SigningRegisterRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(ExportSigningRegistryInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        $grant = $this->access->prepare(
            permission: 'workflows.signing.registry.export',
            fields: ['scope', 'columns', 'registration'],
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
            input: ['scope' => $in->scope, 'columns' => $in->columns, 'registration' => $in->registration],
        );

        $csv = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): string => $this->repository->exportRegistryCsv(
                db: $db,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                scope: $in->scope,
                registration: $in->registration,
                filters: $in->filters,
                columns: $in->columns,
            ),
        );

        return new WorkflowPayloadOutput(['csv' => $csv]);
    }
}
