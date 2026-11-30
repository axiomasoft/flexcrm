<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Ports;

interface ResourceAclRepositoryPort
{
    /**
     * @param list<string> $ids
     * @return ?array<string, list<object>>
     */
    public function fetchResources(object $db, string $type, array $ids, string $actorId): ?array;

    public function resourceExistsInCompany(object $db, string $type, string $id, string $companyId, string $actorId): ?bool;

    /**
     * Returns all ACL rows including expired entries (with `active = false`) so callers fail closed.
     *
     * @param list<string> $ids
     * @return array<string, list<object>>
     */
    public function fetchAclRows(object $db, string $type, array $ids): array;

    /** @return list<object> */
    public function fetchActiveEntityAclEntries(object $db, string $companyId, string $type, string $id): array;

    /** @return array<string, list<string>> */
    public function fetchActorDepartmentsByCompany(object $db, string $actorId): array;

    /**
     * @param list<string> $groupIds
     * @return array<string, list<string>>
     */
    public function fetchActorGroupsByCompany(object $db, string $actorId, array $groupIds): array;

    /**
     * @param array<string, list<object>> $resourcesById
     * @param list<string> $ids
     * @return array<string, list<string>>
     */
    public function fetchResourceDepartments(object $db, string $type, array $resourcesById, array $ids): array;
}
