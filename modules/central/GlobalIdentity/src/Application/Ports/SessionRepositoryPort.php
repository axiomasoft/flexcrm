<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use DateTimeImmutable;

interface SessionRepositoryPort
{
    public function ensureSpaOAuthClientId(string $clientId, string $name): string;

    /** @param array<string, mixed> $attributes */
    public function createSession(array $attributes): void;

    /** @param array<string, mixed> $attributes */
    public function createRefreshToken(array $attributes): void;

    public function findLiveSessionBySecretDigest(
        string $identity,
        string $sessionId,
        string $secretDigestHex,
        DateTimeImmutable $now,
    ): ?object;

    public function findLiveSession(string $identity, string $sessionId, DateTimeImmutable $now): ?object;

    public function touchSession(string $sessionId, DateTimeImmutable $lastSeenAt, DateTimeImmutable $idleExpiresAt): void;

    public function updateActiveScope(string $sessionId, string $account, ?string $company): void;

    public function findRefreshTokenIdentityByDigest(string $tokenDigestHex): ?string;

    public function findRefreshTokenByDigest(string $tokenDigestHex): ?object;

    public function hasReuseDetectedInFamily(string $identity, string $familyId): bool;

    public function markRefreshTokenReuseDetected(string $tokenDigestHex, DateTimeImmutable $detectedAt): void;

    public function markRefreshTokenRotated(string $tokenDigestHex, DateTimeImmutable $rotatedAt): void;

    public function revokeSessionAndRefreshTokens(string $identity, string $sessionId, DateTimeImmutable $revokedAt): void;
}
