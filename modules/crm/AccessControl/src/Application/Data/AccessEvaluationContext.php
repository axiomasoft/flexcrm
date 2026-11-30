<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Data;

use Closure;
use FlexChassis\Kernel\Scope\ScopeMode;

final readonly class AccessEvaluationContext
{
    /**
     * @param ?Closure(): int $remainingMs
     * @param ?Closure(): int $statementTimeoutMs
     */
    public function __construct(
        public string $accountId,
        public string $incarnation,
        public string $companyId,
        public ScopeMode $companyMode,
        public string $actorId,
        public string $activeRoleId,
        public string $activeRoleSlug,
        public int $roleRevision,
        public int $policyEpoch,
        public int $accessEpoch,
        public int $orgEpoch,
        private ?Closure $remainingMs = null,
        private ?Closure $statementTimeoutMs = null,
    ) {}

    public function hasDeadline(): bool
    {
        return $this->remainingMs !== null && $this->statementTimeoutMs !== null;
    }

    public function remainingMs(): ?int
    {
        return $this->remainingMs === null ? null : ($this->remainingMs)();
    }

    public function statementTimeoutMs(int $capMs): int
    {
        return $this->statementTimeoutMs === null ? $capMs : min($capMs, ($this->statementTimeoutMs)());
    }

    /** @return array<string, string|int> */
    public function toClaims(): array
    {
        return [
            'account_id' => $this->accountId,
            'incarnation' => $this->incarnation,
            'company_id' => $this->companyId,
            'company_mode' => $this->companyMode->value,
            'actor_id' => $this->actorId,
            'active_role_id' => $this->activeRoleId,
            'active_role_slug' => $this->activeRoleSlug,
            'role_revision' => $this->roleRevision,
            'policy_epoch' => $this->policyEpoch,
            'access_epoch' => $this->accessEpoch,
            'org_epoch' => $this->orgEpoch,
        ];
    }
}
