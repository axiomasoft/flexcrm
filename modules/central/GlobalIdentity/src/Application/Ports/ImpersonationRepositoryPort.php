<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use DateTimeImmutable;

interface ImpersonationRepositoryPort
{
    public function createGrant(
        string $support,
        string $approver,
        string $target,
        string $account,
        string $ticket,
        string $reason,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $expiresAt,
    ): string;

    public function lockActiveGrant(string $grantId, string $supportIdentity, DateTimeImmutable $minimumExpiresAt): ?object;

    public function hasLiveGrant(
        string $grantId,
        string $targetIdentity,
        string $supportIdentity,
        string $account,
        DateTimeImmutable $now,
    ): bool;
}
