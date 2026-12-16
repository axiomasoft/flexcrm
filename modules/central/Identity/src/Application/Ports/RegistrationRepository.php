<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Ports;

use DateTimeImmutable;
use SensitiveParameter;

interface RegistrationRepository
{
    public function enqueue(string $id, string $tokenDigest, string $ciphertext, DateTimeImmutable $expiresAt): void;

    /** @return array{id: string, ciphertext: string}|null */
    public function lockPendingDelivery(DateTimeImmutable $now): ?array;

    public function lease(string $id, string $lease, DateTimeImmutable $until): void;

    public function completeDelivery(string $id, string $lease, DateTimeImmutable $now, bool $discard): void;

    public function pruneExpired(DateTimeImmutable $now): void;

    /** @return array{id: string, ciphertext: string}|null */
    public function lockUnredeemed(string $tokenDigest, DateTimeImmutable $now): ?array;

    public function consume(string $id, DateTimeImmutable $now): void;

    public function emailInUse(string $email): bool;

    public function createVerified(string $email, string $fullName, #[SensitiveParameter] string $passwordHash, DateTimeImmutable $now): bool;
}
