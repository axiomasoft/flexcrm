<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Ports;

use FlexCrm\Modules\AccessControl\Application\Data\AccessEvaluationContext;

interface AccessAuthorityQueryPort
{
    public function assertBoundConnection(AccessEvaluationContext $context, int $timeoutMs): object;

    public function fetchPolicySnapshot(object $db, string $accountId): object;

    /** @param ?array{string, string, string, int, string} $session */
    public function fetchActiveRoleState(object $db, AccessEvaluationContext $context, ?array $session = null): ?object;

    /** @return array<string, array<string, mixed>> */
    public function fetchRoleMatrix(object $db, string $roleId): array;

    /**
     * @param array<string, array<string, mixed>> $grants
     * @return array<string, array{ids: list<string>, roots: list<string>, tree: bool, membership_filter: ?string}>
     */
    public function resolveDepartmentPlans(object $db, AccessEvaluationContext $context, ?string $pin, array $grants): array;

    /** @return list<string> */
    public function resolveHoldingSubtreeCompanies(object $db, string $actorId, string $companyId): array;

    /**
     * @param list<string> $departmentIds
     * @return array<string, list<string>>
     */
    public function fetchDepartmentAncestors(object $db, string $companyId, array $departmentIds): array;

    public function tryAcquireEntityAclLock(object $db, string $companyId, string $type, string $id): bool;

    public function currentTransactionEpoch(object $db): int;

    public function canonicalPolicyHash(array $policy): string;
}
