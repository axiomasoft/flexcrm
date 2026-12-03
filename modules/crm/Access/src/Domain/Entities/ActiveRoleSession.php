<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Entities;

use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use InvalidArgumentException;

/**
 * Immutable session state enforcing the SingleActiveRole invariant (`|active_roles| <= 1`) per session (`ADR-N18`).
 *
 * @phpstan-import-type ActiveRoleSessionRecord from ActiveRoleSessionRepository
 */
final readonly class ActiveRoleSession
{
    public function __construct(
        public string $accountId,
        public string $sessionId,
        public string $userId,
        public ?string $activeRoleId = null,
        public ?string $fallbackRoleId = null,
        public ?string $activeAssignmentId = null,
        public ?string $boundCompanyId = null,
        public int $roleEpoch = 1,
        public string $updatedAt = '',
    ) {
        if ($accountId === '' || $sessionId === '' || $userId === '') {
            throw new InvalidArgumentException('ActiveRoleSession requires non-empty accountId, sessionId, and userId.');
        }

        if ($roleEpoch < 1) {
            throw new InvalidArgumentException('ActiveRoleSession roleEpoch must be >= 1.');
        }
    }

    public function hasActiveRole(): bool
    {
        return $this->activeRoleId !== null && $this->activeRoleId !== '';
    }

    public function activeRoleCount(): int
    {
        return $this->hasActiveRole() ? 1 : 0;
    }

    public function matchesRole(string $roleId): bool
    {
        return $this->activeRoleId !== null && hash_equals($this->activeRoleId, $roleId);
    }

    /**
     * @param ActiveRoleSessionRecord $record
     */
    public static function fromRecord(array $record): self
    {
        return new self(
            accountId: $record['account_id'],
            sessionId: $record['session_id'],
            userId: $record['user_id'],
            activeRoleId: $record['active_role_id'],
            fallbackRoleId: $record['fallback_role_id'],
            activeAssignmentId: $record['active_assignment_id'],
            boundCompanyId: $record['bound_company_id'],
            roleEpoch: $record['role_epoch'],
            updatedAt: $record['updated_at'],
        );
    }

    /**
     * @return ActiveRoleSessionRecord
     */
    public function toRecord(): array
    {
        return [
            'account_id' => $this->accountId,
            'session_id' => $this->sessionId,
            'user_id' => $this->userId,
            'active_role_id' => $this->activeRoleId,
            'fallback_role_id' => $this->fallbackRoleId,
            'active_assignment_id' => $this->activeAssignmentId,
            'bound_company_id' => $this->boundCompanyId,
            'role_epoch' => $this->roleEpoch,
            'updated_at' => $this->updatedAt,
        ];
    }
}
