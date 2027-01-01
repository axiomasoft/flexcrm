<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\CreateSigningEnvelopeRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

#[Operation(
    id: 'workflows.signing.profiles.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Create an immutable versioned signing profile in simulator mode',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/signing/profiles', successStatus: 201)]
#[RequiresPermission('workflows.signing.profile.manage')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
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
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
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
