<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Domain\EntitlementDecision;

interface EntitlementEvaluationPort
{
    /**
     * @param  list<string>  $featureKeys
     * @return array<string, EntitlementDecision>
     */
    public function decideMany(AuthorityGrant $grant, array $featureKeys, ?DateTimeImmutable $effectiveAt = null): array;

    /**
     * @param  list<string>  $featureKeys
     * @return array<string, EntitlementDecision>
     */
    public function decideWithinPolicyMutation(
        AuthorityGrant $grant,
        array $featureKeys,
        DateTimeImmutable $effectiveAt,
        int $epoch,
    ): array;
}
