<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use FlexCrm\Modules\AccessControl\Application\Actions\EvaluateAccessBatchAction;
use FlexCrm\Modules\AccessControl\Application\Actions\FetchEntityAclSnapshotAction;
use FlexCrm\Modules\AccessControl\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\AccessControl\Application\Services\ResourceGrantMatcher;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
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

    public static function unavailable(): HttpProblemException
    {
        return new HttpProblemException('acl_authority_unavailable', 503, true);
    }
}
