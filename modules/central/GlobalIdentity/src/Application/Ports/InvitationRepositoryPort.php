<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use DateTimeImmutable;

interface InvitationRepositoryPort
{
    public function insertInvitation(
        string $id,
        string $account,
        string $company,
        string $role,
        string $inviter,
        string $email,
        DateTimeImmutable $expiresAt,
    ): void;

    public function lockById(string $id): ?object;

    public function claimAcceptance(string $id, string $identity, string $acceptanceKey, ?int $accountEpoch): void;

    public function lockClaimedById(string $id, string $identity): ?object;

    public function markAccepted(string $id, string $identity, DateTimeImmutable $acceptedAt): void;
}
