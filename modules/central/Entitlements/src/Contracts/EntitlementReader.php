<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Contracts;

interface EntitlementReader
{
    /**
     * @param  list<string>  $featureKeys
     * @return array<string, object{allowed: bool, limit: ?string, reason: string}>
     */
    public function decideMany(VerifiedAuthorityGrant $grant, array $featureKeys): array;
}
