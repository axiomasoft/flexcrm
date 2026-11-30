<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use DateTimeImmutable;

interface IdentityRepositoryPort
{
    public function create(string $email, string $name, ?string $phone, ?string $passwordHash): string;

    public function findActiveById(string $identity): ?object;

    public function findActiveByEmail(string $email): ?object;

    public function lockActiveById(string $identity): object;

    public function lockActiveByEmail(string $email): ?object;

    /** @param array<string, mixed> $fields */
    public function incrementProfileVersion(string $identity, array $fields, DateTimeImmutable $updatedAt): int;

    public function updatePassword(string $identity, string $passwordHash, DateTimeImmutable $updatedAt): void;

    public function incrementGlobalRevocationEpoch(string $identity): int;

    public function hasActiveWithGlobalEpoch(string $identity, int $globalEpoch): bool;
}
