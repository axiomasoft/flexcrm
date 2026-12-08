<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Application\Actions\EvaluateAccessBatchAction;
use FlexCrm\Modules\Access\Application\Actions\FetchEntityAclSnapshotAction;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Access\Application\Services\ResourceGrantMatcher;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use stdClass;

final readonly class AccessBatchEvaluator
{
    public function __construct(
        private EvaluateAccessBatchAction $evaluateBatch,
        private FetchEntityAclSnapshotAction $fetchSnapshot,
    ) {}

    public function evaluate(
        AccessEvaluationContext $context,
        string $principalType,
        string $principalId,
        string $sessionKey,
        int $sessionEpoch,
        string $channel,
        array $permissions,
        array $checks,
        ?int $expectedEpoch = null,
    ): array {
        return $this->evaluateBatch->execute(
            $context,
            $checks,
            $expectedEpoch,
            [$principalType, $principalId, $sessionKey, $sessionEpoch, $channel],
            $permissions,
        );
    }

    public function evaluateWire(AccessEvaluationContext $context, array $checks, ?int $expectedEpoch): array
    {
        return $this->evaluateBatch->execute($context, $checks, $expectedEpoch);
    }

    public function entitySnapshot(AccessEvaluationContext $context, string $type, string $id): array
    {
        return $this->fetchSnapshot->execute($context, $type, $id);
    }

    public static function denyReason(stdClass $features, bool $active, array $check, ?array $grant): ?string
    {
        return ResourceGrantMatcher::denyReason($features, $active, $check, $grant);
    }

    public static function unavailable(): DomainProblem
    {
        return AccessControlProblems::fromCode('acl_authority_unavailable', 503, retryable: true);
    }
}
