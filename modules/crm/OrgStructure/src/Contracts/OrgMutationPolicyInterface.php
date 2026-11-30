<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts;

interface OrgMutationPolicyInterface
{
    public function assertMutationAllowed(
        string $accountId,
        string $companyId,
        string $actorId,
        string $roleId,
        int $accessEpoch,
        int $roleRevision,
        int $sessionEpoch,
    ): void;
}
