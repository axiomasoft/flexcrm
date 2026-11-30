<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Requests;

/** Trusted admission data populated server-side by the tenant authentication and authorization boundary. */
final readonly class OrgAccessProof
{
    /** @param list<string> $effectivePermissions @param list<string> $tokenAbilities */
    public function __construct(
        public string $accountId,
        public string $companyId,
        public string $actorId,
        public string $roleId,
        public string $principalType,
        public string $principalId,
        public int $accessEpoch,
        public int $policyEpoch,
        public int $orgEpoch,
        public array $effectivePermissions,
        public array $tokenAbilities = [],
        public int $sessionEpoch = 0,
        public int $roleRevision = 0,
        public ?string $sessionKey = null,
        public array $assignableRoleIds = [],
    ) {
        if (!in_array($principalType, ['spa', 'assertion', 'api_key'], true)) {
            throw new \InvalidArgumentException('Unsupported organization principal type.');
        }
    }

    public function allows(string $capability): bool
    {
        return in_array($capability, $this->effectivePermissions, true)
            && ($this->principalType !== 'api_key' || in_array($capability, $this->tokenAbilities, true));
    }
}
