<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Services;

use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\EntitlementEvaluationPort;
use FlexCrm\Modules\Entitlements\Domain\EntitlementDecision;

final readonly class EntitlementEvaluationService
{
    public function __construct(private EntitlementEvaluationPort $reader) {}

    /**
     * @param  list<string>  $featureKeys
     * @return array<string, EntitlementDecision>
     */
    public function evaluate(AuthorityGrant $grant, array $featureKeys, ?DateTimeImmutable $effectiveAt = null): array
    {
        return $this->reader->decideMany($grant, $featureKeys, $effectiveAt);
    }

    /**
     * @param  list<string>  $featureKeys
     * @return array<string, EntitlementDecision>
     */
    public function evaluateWithinMutation(
        AuthorityGrant $grant,
        array $featureKeys,
        DateTimeImmutable $effectiveAt,
        int $epoch,
    ): array {
        return $this->reader->decideWithinPolicyMutation($grant, $featureKeys, $effectiveAt, $epoch);
    }
}
