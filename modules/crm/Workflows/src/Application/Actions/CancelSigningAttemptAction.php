<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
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

final readonly class CancelSigningAttemptInput
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public string $attemptId;
    public int $expectedVersion;
    public string $reason;

    public function __construct(
        string $attempt,
        int $expectedVersion,
        string $reason,
    ) {
        if (preg_match(self::UUID_PATTERN, $attempt) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_cancel_attempt_input', 422, 'attempt must be a valid UUID.');
        }
        if ($expectedVersion < 1) {
            throw WorkflowsProblems::fromCode('invalid_cancel_attempt_input', 422, 'expectedVersion must be positive.');
        }
        $trimmed = trim($reason);
        if ($trimmed === '' || mb_strlen($trimmed) > 500) {
            throw WorkflowsProblems::fromCode('invalid_cancel_attempt_input', 422, 'reason must be between 1 and 500 characters.');
        }

        $this->attemptId = strtolower($attempt);
        $this->expectedVersion = $expectedVersion;
        $this->reason = $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    public function canonicalPayload(): array
    {
        return [
            'attempt' => $this->attemptId,
            'expectedVersion' => $this->expectedVersion,
            'reason' => $this->reason,
        ];
    }
}

#[Operation(
    id: 'workflows.signing.attempts.cancel',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false,
    summary: 'Request cancellation of an in-flight simulator signing attempt',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/signing/attempts/{attempt}/cancel', successStatus: 202)]
#[RequiresPermission('workflows.signing.attempt.cancel')]
#[RequiresEntitlement(featureKey: 'tasks.dynamic_workflows')]
final readonly class CancelSigningAttemptAction
{
    public function __construct(
        private AccessPipeline $access,
        private ReconcileSigningAttemptRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(CancelSigningAttemptInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($ctx->idempotencyKey === null || $ctx->idempotencyKey === '') {
            throw WorkflowsProblems::fromCode('idempotency_key_required', 400, 'Idempotency-Key header is required.');
        }

        $grant = $this->access->prepare(
            permission: 'workflows.signing.attempt.cancel',
            fields: ['attempt', 'expectedVersion', 'reason'],
            feature: 'tasks.dynamic_workflows',
            input: $in->canonicalPayload(),
        );

        $result = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->requestCancel(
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
