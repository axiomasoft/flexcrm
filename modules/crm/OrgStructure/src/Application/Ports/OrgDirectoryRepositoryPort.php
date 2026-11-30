<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

interface OrgDirectoryRepositoryPort
{
    /** @param array{string, string, bool}|null $cursor */
    public function page(string $collection, ?array $cursor, int $limit): array;

    public function tree(string $collection): array;

    public function one(string $collection, string $id, bool $lock = false): ?array;

    /** @param list<string> $fields */
    public function profile(string $actorId, array $fields): ?object;

    public function memberStatus(string $actorId, bool $lock): ?object;

    public function settingsChangedAt(string $companyId, string $actorId): ?string;

    public function entitlement(string $accountId, bool $includeHierarchy = false): ?object;

    /** @return array{active: bool, policy_epoch: int, org_epoch: int} */
    public function wireAuthority(string $accountId, string $actorId, int $timeoutMs): array;

    public function hierarchyEpoch(): int;

    public function subtree(?string $rootId): ?array;

    public function userContext(string $identity): ?array;
}
