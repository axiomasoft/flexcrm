<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Contracts;

/**
 * Persistence contract for `access.acc_active_role_sessions` enforcing SingleActiveRole (`|active_roles| <= 1`).
 *
 * @phpstan-type ActiveRoleSessionRecord array{
 *     account_id: string,
 *     session_id: string,
 *     user_id: string,
 *     active_role_id: ?string,
 *     fallback_role_id: ?string,
 *     active_assignment_id: ?string,
 *     bound_company_id: ?string,
 *     role_epoch: int,
 *     updated_at: string
 * }
 */
interface ActiveRoleSessionRepository
{
    /**
     * @return ActiveRoleSessionRecord|null
     */
    public function findBySession(string $accountId, string $sessionId): ?array;

    /**
     * @return list<ActiveRoleSessionRecord>
     */
    public function findActiveForUser(string $accountId, string $userId): array;

    /**
     * @param ActiveRoleSessionRecord $session
     */
    public function upsertSession(array $session): void;

    /**
     * Switches the single active role for a session and monotonically increments `role_epoch`.
     *
     * @return ActiveRoleSessionRecord
     */
    public function switchActiveRole(
        string $accountId,
        string $sessionId,
        string $userId,
        string $activeRoleId,
        ?string $activeAssignmentId,
        ?string $boundCompanyId,
    ): array;

    public function invalidateForRole(string $accountId, string $roleId): int;
}
