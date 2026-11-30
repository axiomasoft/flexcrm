<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use DateTimeImmutable;

interface MembershipRepositoryPort
{
    /** @return list<object> */
    public function listActiveAccounts(string $identity): array;

    public function requireActiveAccount(string $identity, string $account): object;

    public function findMembership(string $identity, string $account): ?object;

    public function markRemoved(string $identity, string $account, int $nextEpoch, DateTimeImmutable $removedAt): void;

    public function clearActiveAccountOnSessions(string $identity, string $account): void;

    public function touchLastAccessed(string $identity, string $account, DateTimeImmutable $accessedAt): void;

    public function findAccountRevocationEpoch(string $identity, string $account): ?int;

    public function activateMembership(string $identity, string $account, string $company, DateTimeImmutable $joinedAt): void;
}
