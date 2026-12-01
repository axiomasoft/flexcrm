<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

final readonly class McpIdentity
{
    public function __construct(
        public string $accountId,
        public string $incarnation,
        public string $companyId,
        public string $companyMode,
        public string $actorId,
        public string $activeRoleId,
        public string $activeRoleSlug,
        public int $roleRevision,
        public int $policyEpoch,
        public int $accessEpoch,
        public int $orgEpoch,
    ) {}
}
