<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\SigningRegisterRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class RegisterSigningEnvelopeInput
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public string $envelopeId;
    public string $series;
    public int $expectedVersion;

    public function __construct(
        string $id,
        string $series,
        int $expectedVersion,
        ?string $registrationScopeId = null,
    ) {
        if ($registrationScopeId !== null) {
            throw WorkflowsProblems::fromCode(
                'signing_registration_scope_override_forbidden',
                422,
                'registrationScopeId is derived by the server from the envelope legal entity and cannot be overridden.',
            );
        }
        if (preg_match(self::UUID_PATTERN, $id) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_register_input', 422, 'id must be a valid UUID.');
        }
        if (preg_match('/\A[A-Z0-9_-]{1,32}\z/', $series) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_register_input', 422, 'series must match ^[A-Z0-9_-]{1,32}$.');
        }
        if ($expectedVersion < 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_register_input', 422, 'expectedVersion must be positive.');
        }

        $this->envelopeId = strtolower($id);
        $this->series = $series;
        $this->expectedVersion = $expectedVersion;
    }

    /**
     * @return array<string, mixed>
     */
    public function canonicalPayload(): array
    {
        return [
            'id' => $this->envelopeId,
            'series' => $this->series,
            'expectedVersion' => $this->expectedVersion,
        ];
    }
}

#[Operation(
    id: 'workflows.signing.registry.register',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false,
    summary: 'Assign a sequential registration number to a signing envelope within its legal entity scope',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/signing/envelopes/{id}/register', successStatus: 200)]
#[RequiresPermission('workflows.signing.registry.register')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
final readonly class RegisterSigningEnvelopeAction
{
    public function __construct(
        private AccessPipeline $access,
        private SigningRegisterRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(RegisterSigningEnvelopeInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($ctx->idempotencyKey === null || $ctx->idempotencyKey === '') {
            throw WorkflowsProblems::fromCode('idempotency_key_required', 400, 'Idempotency-Key header is required.');
        }

        $grant = $this->access->prepare(
            permission: 'workflows.signing.registry.register',
            fields: ['id', 'series', 'expectedVersion'],
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
            input: $in->canonicalPayload(),
        );

        $receipt = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->registerEnvelope(
                db: $db,
                companyId: $grant->companyId,
                envelopeId: $in->envelopeId,
                series: $in->series,
                expectedVersion: $in->expectedVersion,
                idempotencyKey: $ctx->idempotencyKey,
            ),
        );

        return new WorkflowPayloadOutput($receipt);
    }
}
