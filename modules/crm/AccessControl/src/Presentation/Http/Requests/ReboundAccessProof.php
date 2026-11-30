<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Requests;

use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;

final readonly class ReboundAccessProof implements AccessProofContract
{
    /**
     * @param list<string> $effectivePermissions
     * @param list<string> $tokenAbilities
     * @param list<string> $assignableRoleIds
     */
    public function __construct(
        private string $accountId,
        private string $companyId,
        private string $actorId,
        private string $roleId,
        private string $principalType,
        private string $principalId,
        private int $accessEpoch,
        private int $policyEpoch,
        private int $orgEpoch,
        private array $effectivePermissions,
        private array $tokenAbilities,
        private int $sessionEpoch,
        private int $roleRevision,
        private ?string $sessionKey,
        private array $assignableRoleIds,
    ) {}

    public static function withActivation(
        AccessProofContract $proof,
        int $accessEpoch,
        int $sessionEpoch,
        int $roleRevision,
        string $sessionKey,
    ): self {
        return new self(
            $proof->accountId(),
            $proof->companyId(),
            $proof->actorId(),
            $proof->roleId(),
            $proof->principalType(),
            $proof->principalId(),
            $accessEpoch,
            $proof->policyEpoch(),
            $proof->orgEpoch(),
            $proof->effectivePermissions(),
            $proof->tokenAbilities(),
            $sessionEpoch,
            $roleRevision,
            $sessionKey,
            $proof->assignableRoleIds(),
        );
    }

    public function allows(string $capability): bool
    {
        return in_array($capability, $this->effectivePermissions, true)
            && ($this->principalType !== 'api_key' || in_array($capability, $this->tokenAbilities, true));
    }

    public function accountId(): string { return $this->accountId; }

    public function companyId(): string { return $this->companyId; }

    public function actorId(): string { return $this->actorId; }

    public function roleId(): string { return $this->roleId; }

    public function principalType(): string { return $this->principalType; }

    public function principalId(): string { return $this->principalId; }

    public function accessEpoch(): int { return $this->accessEpoch; }

    public function policyEpoch(): int { return $this->policyEpoch; }

    public function orgEpoch(): int { return $this->orgEpoch; }

    public function effectivePermissions(): array { return $this->effectivePermissions; }

    public function tokenAbilities(): array { return $this->tokenAbilities; }

    public function sessionEpoch(): int { return $this->sessionEpoch; }

    public function roleRevision(): int { return $this->roleRevision; }

    public function sessionKey(): ?string { return $this->sessionKey; }

    public function assignableRoleIds(): array { return $this->assignableRoleIds; }
}
