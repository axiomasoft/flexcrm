<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Requests;

use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;

/** Trusted admission data populated server-side by the tenant authentication and authorization boundary. */
final readonly class OrgAccessProof implements AccessProofContract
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

    public function accountId(): string
    {
        return $this->accountId;
    }

    public function companyId(): string
    {
        return $this->companyId;
    }

    public function actorId(): string
    {
        return $this->actorId;
    }

    public function roleId(): string
    {
        return $this->roleId;
    }

    public function principalType(): string
    {
        return $this->principalType;
    }

    public function principalId(): string
    {
        return $this->principalId;
    }

    public function accessEpoch(): int
    {
        return $this->accessEpoch;
    }

    public function policyEpoch(): int
    {
        return $this->policyEpoch;
    }

    public function orgEpoch(): int
    {
        return $this->orgEpoch;
    }

    public function effectivePermissions(): array
    {
        return $this->effectivePermissions;
    }

    public function tokenAbilities(): array
    {
        return $this->tokenAbilities;
    }

    public function sessionEpoch(): int
    {
        return $this->sessionEpoch;
    }

    public function roleRevision(): int
    {
        return $this->roleRevision;
    }

    public function sessionKey(): ?string
    {
        return $this->sessionKey;
    }

    public function assignableRoleIds(): array
    {
        return $this->assignableRoleIds;
    }
}
