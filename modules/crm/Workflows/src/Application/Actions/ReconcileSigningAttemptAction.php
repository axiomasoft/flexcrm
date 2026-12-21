<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\ReconcileSigningAttemptInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\ReconcileSigningAttemptRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

#[Operation(
    id: 'workflows.signing.attempts.reconcile',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false,
    summary: 'Reconcile an existing signing attempt by its original operationId without creating a new provider effect',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/signing/attempts/{attempt}/reconcile', successStatus: 202)]
#[RequiresPermission('workflows.signing.attempt.reconcile')]
#[RequiresEntitlement(featureKey: 'tasks.dynamic_workflows')]
final readonly class ReconcileSigningAttemptAction
{
    public function __construct(
        private AccessPipeline $access,
        private ReconcileSigningAttemptRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(ReconcileSigningAttemptInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($ctx->idempotencyKey === null || $ctx->idempotencyKey === '') {
            throw WorkflowsProblems::fromCode('idempotency_key_required', 400, 'Idempotency-Key header is required.');
        }

        $grant = $this->access->prepare(
            permission: 'workflows.signing.attempt.reconcile',
            fields: ['attempt', 'expectedVersion', 'reason'],
            feature: 'tasks.dynamic_workflows',
            input: $in->canonicalPayload(),
        );

        $result = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->requestReconcile(
                db: $db,
                companyId: $grant->companyId,
                attemptId: $in->attemptId,
                expectedVersion: $in->expectedVersion,
                reason: $in->reason,
                idempotencyKey: $ctx->idempotencyKey,
            ),
        );

        return new WorkflowPayloadOutput($result);
    }
}
