<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Contracts;

use Illuminate\Database\ConnectionInterface;

final readonly class PreparedAuthorization
{
    public function __construct(
        public ConnectionInterface $connection,
        public string $accountId,
        public string $companyId,
        public string $actorId,
        public string $principalType,
        public string $principalId,
        public string $activeRoleId,
        public string $activeRoleSlug,
        public string $sessionId,
        public string $assignmentId,
        public int $sessionEpoch,
        public int $roleRevision,
        public int $policyEpoch,
        public int $accessEpoch,
        public int $orgScopeEpoch,
        public int $hierarchyEpoch,
        public string $permission,
        public ResolvedFieldPolicy $fields,
        public bool $staleEntitlements = false,
        public string $dataScope = 'none',
        public array $departmentPlan = [],
        public array $condition = [],
        public array $stageScope = [],
        public array $companyScopeIds = [],
        public bool $mutation = false,
    ) {}
}
