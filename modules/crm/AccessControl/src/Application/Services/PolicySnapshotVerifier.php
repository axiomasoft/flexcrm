<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Services;

use FlexCrm\Modules\AccessControl\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use FlexCrm\Modules\OrgStructure\Contracts\SignedSnapshotVerifierInterface;
use RuntimeException;
use stdClass;

final readonly class PolicySnapshotVerifier
{
    public function __construct(private SignedSnapshotVerifierInterface $verifier) {}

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

    public static function unavailable(): HttpProblemException
    {
        return new HttpProblemException('acl_authority_unavailable', 503, true);
    }
}
