<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Contracts;

use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Domain\EntitlementDecision;

interface EntitlementReader
{
    /** @param list<string> $featureKeys
     * @return array<string, EntitlementDecision>
     */
    public function decideMany(AuthorityGrant $grant, array $featureKeys): array;
}
