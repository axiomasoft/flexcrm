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

final readonly class ReadSigningRegistryInput
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const array ALLOWED_VIEWS = ['list', 'board'];
    private const array ALLOWED_SCOPES = ['own', 'department', 'all'];
    private const array ALLOWED_REGISTRATIONS = ['registered', 'unregistered'];
    private const array ALLOWED_STATUSES = ['draft', 'ready', 'pending', 'complete', 'refused', 'expired', 'cancelled'];

    public string $view;
    public string $scope;
    public string $registration;
    public ?string $q;
    public ?string $partyId;
    public ?string $status;
    public ?string $series;
    public ?int $registrationNumber;
    public ?string $from;
    public ?string $until;
    public ?string $cursor;
    public int $limit;

    public function __construct(
        string $view = 'list',
        string $scope = 'own',
        string $registration = 'registered',
        ?string $q = null,
        ?string $partyId = null,
        ?string $status = null,
        ?string $series = null,
        ?int $registrationNumber = null,
        ?string $from = null,
        ?string $until = null,
        ?string $cursor = null,
        int $limit = 25,
    ) {
        if (!in_array($view, self::ALLOWED_VIEWS, true)) {
            throw WorkflowsProblems::fromCode('invalid_signing_registry_input', 422, 'view must be list or board.');
        }
        if (!in_array($scope, self::ALLOWED_SCOPES, true)) {
            throw WorkflowsProblems::fromCode('invalid_signing_registry_input', 422, 'scope must be own, department, or all.');
        }
        if (!in_array($registration, self::ALLOWED_REGISTRATIONS, true)) {
            throw WorkflowsProblems::fromCode('invalid_signing_registry_input', 422, 'registration must be registered or unregistered.');
        }
        if ($partyId !== null && $partyId !== '' && preg_match(self::UUID_PATTERN, $partyId) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_registry_input', 422, 'partyId must be a valid UUID.');
        }
        if ($status !== null && $status !== '' && !in_array($status, self::ALLOWED_STATUSES, true)) {
            throw WorkflowsProblems::fromCode('invalid_signing_registry_input', 422, 'Invalid envelope status filter.');
        }
        if ($series !== null && $series !== '' && preg_match('/\A[A-Z0-9_-]{1,32}\z/', $series) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_registry_input', 422, 'Invalid series filter.');
        }
        if ($registrationNumber !== null && $registrationNumber < 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_registry_input', 422, 'registrationNumber must be positive.');
        }
        if ($limit < 1 || $limit > 100) {
            throw WorkflowsProblems::fromCode('invalid_signing_registry_input', 422, 'limit must be between 1 and 100.');
        }

        $this->view = $view;
        $this->scope = $scope;
        $this->registration = $registration;
        $this->q = $q !== null && trim($q) !== '' ? trim($q) : null;
        $this->partyId = $partyId !== null && $partyId !== '' ? strtolower($partyId) : null;
        $this->status = $status !== null && $status !== '' ? $status : null;
        $this->series = $series !== null && $series !== '' ? $series : null;
        $this->registrationNumber = $registrationNumber;
        $this->from = $from !== null && $from !== '' ? $from : null;
        $this->until = $until !== null && $until !== '' ? $until : null;
        $this->cursor = $cursor !== null && $cursor !== '' ? $cursor : null;
        $this->limit = $limit;
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return array_filter([
            'q' => $this->q,
            'partyId' => $this->partyId,
            'status' => $this->status,
            'series' => $this->series,
            'registrationNumber' => $this->registrationNumber,
            'from' => $this->from,
            'until' => $this->until,
        ], static fn (mixed $v): bool => $v !== null);
    }
}

#[Operation(
    id: 'workflows.signing.envelopes.list',
    mutation: false,
    transactional: false,
    summary: 'List, filter, and count authorized signing envelopes in list or board view',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/signing/envelopes', successStatus: 200)]
#[RequiresPermission('workflows.signing.registry.view')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
final readonly class ReadSigningRegistryQuery
{
    public function __construct(
        private AccessPipeline $access,
        private SigningRegisterRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(ReadSigningRegistryInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        $grant = $this->access->prepare(
            permission: 'workflows.signing.registry.view',
            fields: ['view', 'scope', 'registration', 'limit'],
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
            input: ['view' => $in->view, 'scope' => $in->scope, 'registration' => $in->registration],
        );

        $page = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->listRegistry(
                db: $db,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                scope: $in->scope,
                registration: $in->registration,
                filters: $in->filters(),
                cursor: $in->cursor,
                limit: $in->limit,
            ),
        );

        return new WorkflowPayloadOutput($page);
    }
}
