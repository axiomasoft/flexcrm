<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Workflows\Application\Dtos\PreparePersonnelCaseInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\PreparePersonnelCaseRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class StopPersonnelBatchInput
{
    public function __construct(
        public string $batch,
        public int $expectedVersion,
        public string $reason,
    ) {
        PreparePersonnelCaseInput::assertUuid($batch, 'batch');
        if ($expectedVersion < 1) {
            throw WorkflowsProblems::fromCode('invalid_expected_version', 422, 'expectedVersion must be >= 1.');
        }
        if (trim($reason) === '' || strlen($reason) > 512) {
            throw WorkflowsProblems::fromCode('invalid_reason', 422, 'reason must be between 1 and 512 characters.');
        }
    }

    /** @return array<string, mixed> */
    public function canonicalPayload(): array
    {
        return [
            'batch' => strtolower($this->batch),
            'expectedVersion' => $this->expectedVersion,
            'reason' => trim($this->reason),
        ];
    }
}

#[Operation(
    id: 'workflows.signing.personnel.stop_batch',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false,
    summary: 'Stop remaining unstarted items in a personnel signing batch',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/signing/personnel-batches/{batch}/stop', successStatus: 200)]
#[RequiresPermission('workflows.signing.personnel.manage')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
final readonly class StopPersonnelBatchAction
{
    public function __construct(
        private AccessPipeline $access,
        private PreparePersonnelCaseRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(StopPersonnelBatchInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($ctx->idempotencyKey === null || $ctx->idempotencyKey === '') {
            throw WorkflowsProblems::fromCode('idempotency_key_required', 400, 'Idempotency-Key header is required.');
        }

        $grant = $this->access->prepare(
            permission: 'workflows.signing.personnel.manage',
            fields: ['batch', 'expectedVersion', 'reason'],
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
            input: $in->canonicalPayload(),
        );

        $stopped = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->stopBatch(
                db: $db,
                companyId: $grant->companyId,
                batchId: $in->batch,
                expectedVersion: $in->expectedVersion,
            ),
        );

        return new WorkflowPayloadOutput($stopped);
    }
}
