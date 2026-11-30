<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use DateTimeImmutable;

interface RevocationRepositoryPort
{
    public function revokeAllSessionsAndRefreshTokens(string $identity, DateTimeImmutable $revokedAt): void;

    /** @return list<object{id: string, account_id: string}> */
    public function revokeAllActivePersonalAccessTokens(string $identity, DateTimeImmutable $revokedAt): array;

    public function upsertEpoch(
        string $scope,
        string $identity,
        string $account,
        int $epoch,
        string $reason,
        DateTimeImmutable $updatedAt,
    ): void;

    public function incrementPatEpoch(string $identity, string $account): void;
}
