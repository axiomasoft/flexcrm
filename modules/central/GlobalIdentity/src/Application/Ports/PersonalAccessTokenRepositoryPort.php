<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use DateTimeImmutable;

interface PersonalAccessTokenRepositoryPort
{
    /** @param array<string, mixed> $attributes */
    public function insertToken(array $attributes): void;

    /** @return list<array<string, mixed>> */
    public function listByIdentityAndAccount(string $identity, string $account, int $limit = 200): array;

    public function findActiveToken(string $tokenId, string $identity, string $account, DateTimeImmutable $now): ?object;

    public function hasLiveToken(
        string $tokenId,
        string $identity,
        string $account,
        string $company,
        string $role,
        int $issuedAccountEpoch,
        DateTimeImmutable $now,
    ): bool;

    public function markRevoked(string $tokenId, string $identity, string $account, DateTimeImmutable $revokedAt): bool;
}
