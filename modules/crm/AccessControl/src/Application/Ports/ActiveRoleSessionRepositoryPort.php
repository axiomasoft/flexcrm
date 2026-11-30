<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Ports;

interface ActiveRoleSessionRepositoryPort
{
    public function assertBoundConnection(string $accountId, string $companyId, string $actorId): object;

    public function acquireUserAccessLock(object $db, string $actorId): bool;

    public function assertActiveMember(object $db, string $companyId, string $actorId, bool $write, bool $lock = true): bool;

    public function findWebSession(object $db, string $sessionKey, string $actorId, string $expectedCompanyId, bool $lock): ?object;

    /** @return list<object> */
    public function listAssignableRoles(object $db, string $companyId, string $actorId, bool $lock): array;

    public function lockCompanyRoleRevision(object $db, string $roleId, string $companyId, int $roleRevision): bool;

    public function fetchPolicyRow(object $db, string $accountId, bool $lock): object;

    public function findSwitchReceipt(object $db, string $companyId, string $accountId, string $actorId, string $receiptKey, string $digest): ?array;

    /** @return array{response: array<string, mixed>, payload: array<string, mixed>, sequence: int, session_epoch: int} */
    public function persistRoleSwitch(
        object $db,
        string $accountId,
        string $companyId,
        string $actorId,
        string $sessionKey,
        object $role,
        ?object $oldSession,
        string $receiptKey,
        string $digest,
        int $policyEpoch,
        string $capabilitiesHash,
    ): array;

    public function canonicalSwitchDigest(string $companyId, string $roleId): string;
}
