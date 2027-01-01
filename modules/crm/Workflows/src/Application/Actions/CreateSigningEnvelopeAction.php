<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\CreateSigningEnvelopeInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\CreateSigningEnvelopeRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Wire\FilesSealedRevisionClient;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

#[Operation(
    id: 'workflows.signing.envelopes.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false,
    summary: 'Create an immutable signing envelope bound to a verified Files sealed revision',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/signing/envelopes', successStatus: 201)]
#[RequiresPermission('workflows.signing.envelope.create')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
final readonly class CreateSigningEnvelopeAction
{
    public function __construct(
        private AccessPipeline $access,
        private FilesSealedRevisionClient $files,
        private CreateSigningEnvelopeRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(CreateSigningEnvelopeInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($ctx->idempotencyKey === null || $ctx->idempotencyKey === '') {
            throw WorkflowsProblems::fromCode('idempotency_key_required', 400, 'Idempotency-Key header is required.');
        }

        $grant = $this->access->prepare(
            permission: 'workflows.signing.envelope.create',
            fields: ['workflowInstanceId', 'legalEntityRef', 'nodeId', 'revisionKind', 'revisionRef', 'digest', 'routeVersion', 'supersedesId', 'parties', 'subjectRef'],
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
            input: $in->canonicalPayload(),
        );

        // Verify the exact quadruple with Files outside any CRM database transaction (S04).
        $verified = $this->files->verifySealedRevision(
            grant: $grant,
            nodeId: $in->nodeId,
            revisionKind: $in->revisionKind,
            revisionRef: $in->revisionRef,
            digest: $in->digest,
        );

        $confirmedInput = new CreateSigningEnvelopeInput(
            workflowInstanceId: $in->workflowInstanceId,
            legalEntityRef: $in->legalEntityRef,
            nodeId: $verified['nodeId'],
            revisionKind: $verified['revisionKind'],
            revisionRef: $verified['revisionRef'],
            digest: $verified['digest'],
            routeVersion: $in->routeVersion,
            parties: $in->parties,
            subjectRef: $in->subjectRef,
            supersedesId: $in->supersedesId,
        );

        /** @var array{envelopeRef: string, state: 'draft', version: int, legalEntityRef: string} $created */
        $created = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->createEnvelope(
                db: $db,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                idempotencyKey: $ctx->idempotencyKey,
                input: $confirmedInput,
            ),
        );

        return new WorkflowPayloadOutput($created);
    }
}
