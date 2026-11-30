<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Ports;

interface RoleRepositoryPort
{
    /** @return list<object> */
    public function listRoles(object $db, string $companyId): array;

    public function findRole(
        object $db,
        string $companyId,
        string $roleId,
        bool $lock,
        bool $write = false,
        bool $includeArchived = false,
    ): object;

    /** @return array<string, array<string, mixed>> */
    public function matrix(object $db, string $roleId): array;

    public function fetchCurrentEntitlementPolicy(object $db, string $accountId, int $policyEpoch, bool $lock): object;

    public function insertClonedRole(
        object $db,
        string $id,
        string $companyId,
        string $code,
        string $name,
        string $scopeCeiling,
        string $sourceRoleId,
        int $hierarchyRank,
    ): void;

    public function archiveRole(object $db, string $roleId): void;

    /** @param array<string, array<string, mixed>> $matrix */
    public function replacePermissions(
        object $db,
        string $roleId,
        string $companyId,
        string $scopeCeiling,
        array $matrix,
        bool $deleteExisting,
    ): void;

    /** @return array{access_epoch: int, role_revision: int} */
    public function bumpRoleHoldersAndActorEpoch(
        object $db,
        string $companyId,
        string $roleId,
        string $actorPrincipalType,
        string $actorPrincipalId,
        bool $bumpHolders,
    ): array;
}
