<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Organization\Contracts\SignedSnapshotVerifier;
use RuntimeException;
use stdClass;

final readonly class PolicySnapshotVerifier
{
    public function __construct(private SignedSnapshotVerifier $verifier) {}

    public function verifyForRead(AccessEvaluationContext $context, object $snapshot): stdClass
    {
        try {
            $policy = $this->verifier->verify($context->accountId, $snapshot->payload_jcs, $snapshot->ed25519_sig, $snapshot->key_id);
        } catch (RuntimeException) {
            throw self::unavailable();
        }
        if ($policy->policy_epoch !== $context->policyEpoch || strtotime($policy->issued_at) > time()
            || strtotime($policy->read_stale_until) <= time()) {
            throw self::unavailable();
        }

        return $policy;
    }

    public static function unavailable(): DomainProblem
    {
        return AccessControlProblems::fromCode('acl_authority_unavailable', 503, retryable: true);
    }
}
