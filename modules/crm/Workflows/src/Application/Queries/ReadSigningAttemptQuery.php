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

final readonly class ReadSigningAttemptInput
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public string $attempt;

    public function __construct(string $attempt)
    {
        if (preg_match(self::UUID_PATTERN, $attempt) !== 1) {
            throw WorkflowsProblems::fromCode('invalid_signing_attempt_id', 422, 'attempt must be a valid UUID.');
        }

        $this->attempt = strtolower($attempt);
    }
}

#[Operation(
    id: 'workflows.signing.attempts.read',
    mutation: false,
    transactional: false,
    summary: 'Read signing attempt status scoped to authorized party or envelope viewer',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/signing/attempts/{attempt}', successStatus: 200)]
#[RequiresPermission('workflows.signing.attempt.view')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
final readonly class ReadSigningAttemptQuery
{
    public function __construct(
        private AccessPipeline $access,
        private AdvanceSigningPartyRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(ReadSigningAttemptInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        $grant = $this->access->prepare(
            permission: 'workflows.signing.attempt.view',
            fields: ['attempt'],
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
            input: ['attempt' => $in->attempt],
        );

        $attempt = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): ?array => $this->repository->readAttempt(
                db: $db,
                companyId: $grant->companyId,
                attemptId: $in->attempt,
                actorId: $grant->actorId,
                canViewAll: false,
            ),
        );

        if ($attempt === null) {
            throw WorkflowsProblems::fromCode('signing_attempt_not_found', 404, 'Signing attempt not found.');
        }

        return new WorkflowPayloadOutput($attempt);
    }
}
