<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Contracts;

/**
 * Persistence contract for `access.acc_role_assignments` and `access.acc_entity_shares` (`ADR-N18`).
 *
 * @phpstan-type RoleAssignmentRecord array{
 *     account_id: string,
 *     id: string,
 *     user_id: string,
 *     role_id: string,
 *     scope_kind: string,
 *     scope_company_id: ?string,
 *     scope_ltree: ?string,
 *     resource_ref: ?string,
 *     allowed_stage_ids: ?list<string>,
 *     is_active: bool,
 *     created_at: string,
 *     updated_at: string
 * }
 * @phpstan-type EntityShareRecord array{
 *     account_id: string,
 *     id: string,
 *     company_id: string,
 *     resource_ref: string,
 *     grantee_kind: string,
 *     grantee_id: string,
 *     permission_keys: list<string>,
 *     expires_at: ?string,
 *     created_by: string
 * }
 */
interface RoleAssignmentRepository
{
    /**
     * @return RoleAssignmentRecord|null
     */
    public function findById(string $accountId, string $assignmentId): ?array;

    /**
     * @return list<RoleAssignmentRecord>
     */
    public function findActiveForUser(string $accountId, string $userId): array;

    /**
     * @return list<RoleAssignmentRecord>
     */
    public function findActiveForUserAndRole(string $accountId, string $userId, string $roleId): array;

    /**
     * @param list<string> $departmentPaths
     * @param list<string> $projectGroupIds
     * @return list<EntityShareRecord>
     */
    public function findActiveSharesForSubject(
        string $accountId,
        string $companyId,
        string $userId,
        array $departmentPaths = [],
        array $projectGroupIds = [],
    ): array;

    /**
     * @param RoleAssignmentRecord $assignment
     */
    public function saveAssignment(array $assignment): void;

    public function deactivateAssignment(string $accountId, string $assignmentId): void;

    /**
     * @param EntityShareRecord $share
     */
    public function saveEntityShare(array $share): void;

    public function revokeEntityShare(string $accountId, string $shareId): void;

    public function countActiveOwnershipHolders(string $accountId): int;
}
