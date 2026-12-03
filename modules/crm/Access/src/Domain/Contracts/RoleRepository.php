<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Contracts;

/**
 * Persistence contract for `access.acc_roles` and `access.acc_role_permissions` (`ADR-N18`).
 *
 * @phpstan-type RoleRecord array{
 *     account_id: string,
 *     id: string,
 *     slug: string,
 *     name: string,
 *     archetype: ?string,
 *     required_app_slot: ?string,
 *     is_system: bool,
 *     is_archived: bool,
 *     version: int,
 *     created_at: string,
 *     updated_at: string
 * }
 * @phpstan-type RolePermissionRecord array{
 *     account_id: string,
 *     role_id: string,
 *     permission_key: string,
 *     data_scope: string,
 *     fls_overrides: array<string, mixed>,
 *     allowed_stage_ids: ?list<string>,
 *     abac_caveat: ?array<string, mixed>
 * }
 */
interface RoleRepository
{
    /**
     * @return RoleRecord|null
     */
    public function findById(string $accountId, string $roleId): ?array;

    /**
     * @return RoleRecord|null
     */
    public function findBySlug(string $accountId, string $slug): ?array;

    /**
     * @return list<RoleRecord>
     */
    public function findAllForAccount(string $accountId, bool $includeArchived = false): array;

    /**
     * @return array<string, RolePermissionRecord> Keyed by `permission_key`
     */
    public function permissionsForRole(string $accountId, string $roleId): array;

    /**
     * @param RoleRecord $role
     */
    public function saveRole(array $role): void;

    /**
     * @param list<RolePermissionRecord> $permissions
     */
    public function replacePermissions(string $accountId, string $roleId, array $permissions): void;

    public function archiveRole(string $accountId, string $roleId): void;
}
