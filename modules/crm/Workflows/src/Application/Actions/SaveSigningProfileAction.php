<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\CreateSigningEnvelopeRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

#[Operation(
    id: 'workflows.signing.profiles.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Create an immutable versioned signing profile in simulator mode',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/signing/profiles', successStatus: 201)]
#[RequiresPermission('workflows.signing.profile.manage')]
#[RequiresEntitlement(featureKey: 'tasks.dynamic_workflows')]
final readonly class SaveSigningProfileAction
{
    public function __construct(
        private AccessPipeline $access,
        private CreateSigningEnvelopeRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(SaveSigningProfileInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($ctx->idempotencyKey === null || $ctx->idempotencyKey === '') {
            throw WorkflowsProblems::fromCode('idempotency_key_required', 400, 'Idempotency-Key header is required.');
        }

        $grant = $this->access->prepare(
            permission: 'workflows.signing.profile.manage',
            fields: ['legalEntityRef', 'provider', 'simulatorScenario', 'validFrom', 'expectedVersion'],
            feature: 'tasks.dynamic_workflows',
            input: [
                'legalEntityRef' => strtolower($in->legalEntityRef),
                'provider' => $in->provider,
                'simulatorScenario' => $in->simulatorScenario,
                'validFrom' => $in->validFrom,
                'expectedVersion' => $in->expectedVersion,
            ],
        );

        /** @var array{profileRef: string, legalEntityRef: string, provider: string, profileVersion: int} $created */
        $created = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->createSimulatorProfile(
                db: $db,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                idempotencyKey: $ctx->idempotencyKey,
                legalEntityRef: $in->legalEntityRef,
                provider: $in->provider,
                simulatorScenario: $in->simulatorScenario,
                validFrom: $in->validFrom,
                expectedVersion: $in->expectedVersion,
            ),
        );

        return new WorkflowPayloadOutput($created);
    }
}

final readonly class SaveSigningProfileInput
{
    public function __construct(
        public string $legalEntityRef,
        public string $provider,
        public string $simulatorScenario,
        public string $validFrom,
        public int $expectedVersion,
    ) {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $legalEntityRef) !== 1) {
            throw WorkflowsProblems::fromCode('validation_failed', 422, 'Invalid legalEntityRef.');
        }
        // Only simulator profiles are permitted in F9.1; live providers are rejected fail-closed.
        if ($provider !== 'simulator') {
            throw WorkflowsProblems::fromCode('live_provider_disabled', 422, 'Only the simulator provider is enabled.');
        }
        if (preg_match('/\A[a-zA-Z0-9._-]{1,118}\z/', $simulatorScenario) !== 1
            || $expectedVersion < 0
            || strtotime($validFrom) === false) {
            throw WorkflowsProblems::fromCode('validation_failed', 422, 'Invalid signing profile input.');
        }
    }
}
