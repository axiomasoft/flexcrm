<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\AdvanceSigningPartyRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class ReadSigningEnvelopeInput
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public string $id;

    public function __construct(string $id)
    {
        if (preg_match(self::UUID_PATTERN, $id) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_envelope_id', 422, 'id must be a valid UUID.');
        }

        $this->id = strtolower($id);
    }
}

#[Operation(
    id: 'workflows.signing.envelopes.read',
    mutation: false,
    transactional: false,
    summary: 'Read signing envelope party queue, attempt states, and allowed actions',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/signing/envelopes/{id}', successStatus: 200)]
#[RequiresPermission('workflows.signing.envelope.view')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
final readonly class ReadSigningEnvelopeQuery
{
    public function __construct(
        private AccessPipeline $access,
        private AdvanceSigningPartyRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(ReadSigningEnvelopeInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        $grant = $this->access->prepare(
            permission: 'workflows.signing.envelope.view',
            fields: ['id'],
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
            input: ['id' => $in->id],
        );

        $envelope = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): ?array => $this->repository->readEnvelope(
                db: $db,
                companyId: $grant->companyId,
                envelopeId: $in->id,
                actorId: $grant->actorId,
                canSend: true,
            ),
        );

        if ($envelope === null) {
            throw WorkflowsProblems::fromCode('signing_envelope_not_found', 404, 'Signing envelope not found.');
        }

        return new WorkflowPayloadOutput($envelope);
    }
}
