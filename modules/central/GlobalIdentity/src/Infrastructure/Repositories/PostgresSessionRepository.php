<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\SessionRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityDatabase;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class PostgresSessionRepository implements SessionRepositoryPort
{
    public function __construct(private IdentityDatabase $database) {}

    public function ensureSpaOAuthClientId(string $clientId, string $name): string
    {
        $db = $this->database->connection();
        $db->table('identity.cp_oauth_clients')->insertOrIgnore([
            'client_id' => $clientId,
            'name' => $name,
        ]);
        $id = $db->table('identity.cp_oauth_clients')
            ->where('client_id', $clientId)
            ->where('is_active', true)
            ->value('id');

        return is_string($id) ? $id : throw new IdentityProblem('identity_proof_unavailable', 503);
    }

    public function createSession(array $attributes): void
    {
        $digest = $attributes['session_token_digest'];
        unset($attributes['session_token_digest']);
        $this->database->connection()->table('identity.cp_idp_sessions')->insert(
            ['session_token_hash' => self::byteaHex($digest)] + $attributes,
        );
    }

    public function createRefreshToken(array $attributes): void
    {
        $digest = $attributes['token_digest'];
        unset($attributes['token_digest']);
        $this->database->connection()->table('identity.cp_refresh_tokens')->insert(
            ['token_hash' => self::byteaHex($digest)] + $attributes,
        );
    }

    public function findLiveSessionBySecretDigest(
        string $identity,
        string $sessionId,
        string $secretDigestHex,
        DateTimeImmutable $now,
    ): ?object {
        return $this->liveQuery($this->database->connection(), $identity, $sessionId, $now)
            ->where('s.session_token_hash', self::byteaHex($secretDigestHex))
            ->first();
    }

    public function findLiveSession(string $identity, string $sessionId, DateTimeImmutable $now): ?object
    {
        return $this->liveQuery($this->database->connection(), $identity, $sessionId, $now)->first();
    }

    public function touchSession(string $sessionId, DateTimeImmutable $lastSeenAt, DateTimeImmutable $idleExpiresAt): void
    {
        $this->database->connection()
            ->table('identity.cp_idp_sessions')
            ->where('id', $sessionId)
            ->whereNull('revoked_at')
            ->update(['last_seen_at' => $lastSeenAt, 'idle_expires_at' => $idleExpiresAt]);
    }

    public function updateActiveScope(string $sessionId, string $account, ?string $company): void
    {
        $this->database->connection()
            ->table('identity.cp_idp_sessions')
            ->where('id', $sessionId)
            ->update(['active_account_id' => $account, 'active_company_id' => $company]);
    }

    public function findRefreshTokenIdentityByDigest(string $tokenDigestHex): ?string
    {
        $row = $this->database->connection()
            ->table('identity.cp_refresh_tokens')
            ->where('token_hash', self::byteaHex($tokenDigestHex))
            ->first(['identity_id']);

        return $row?->identity_id;
    }

    public function findRefreshTokenByDigest(string $tokenDigestHex): ?object
    {
        return $this->database->connection()
            ->table('identity.cp_refresh_tokens')
            ->where('token_hash', self::byteaHex($tokenDigestHex))
            ->first();
    }

    public function hasReuseDetectedInFamily(string $identity, string $familyId): bool
    {
        return $this->database->connection()
            ->table('identity.cp_refresh_tokens')
            ->where('identity_id', $identity)
            ->where('token_family_id', $familyId)
            ->whereNotNull('reuse_detected_at')
            ->exists();
    }

    public function markRefreshTokenReuseDetected(string $tokenDigestHex, DateTimeImmutable $detectedAt): void
    {
        $this->database->connection()
            ->table('identity.cp_refresh_tokens')
            ->where('token_hash', self::byteaHex($tokenDigestHex))
            ->update(['reuse_detected_at' => $detectedAt]);
    }

    public function markRefreshTokenRotated(string $tokenDigestHex, DateTimeImmutable $rotatedAt): void
    {
        $this->database->connection()
            ->table('identity.cp_refresh_tokens')
            ->where('token_hash', self::byteaHex($tokenDigestHex))
            ->update(['rotated_at' => $rotatedAt]);
    }

    public function revokeSessionAndRefreshTokens(string $identity, string $sessionId, DateTimeImmutable $revokedAt): void
    {
        $db = $this->database->connection();
        $db->table('identity.cp_idp_sessions')
            ->where('identity_id', $identity)
            ->where('id', $sessionId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => $revokedAt]);
        $db->table('identity.cp_refresh_tokens')
            ->where('identity_id', $identity)
            ->where('session_id', $sessionId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => $revokedAt]);
    }

    private function liveQuery(Connection $db, string $identity, string $sessionId, DateTimeImmutable $now): Builder
    {
        return $db->table('identity.cp_idp_sessions as s')
            ->join('identity.cp_identities as i', 'i.id', '=', 's.identity_id')
            ->select('s.*')
            ->where('s.id', $sessionId)
            ->where('s.identity_id', $identity)
            ->whereNull('s.revoked_at')
            ->whereNull('i.deleted_at')
            ->where('i.status', 'active')
            ->whereColumn('s.issued_global_epoch', 'i.global_revocation_epoch')
            ->where('s.idle_expires_at', '>', $now)
            ->where('s.absolute_expires_at', '>', $now);
    }

    private static function byteaHex(string $digestHex): string
    {
        // PostgreSQL bytea hex input avoids passing binary NUL through PDO.
        return '\\x'.$digestHex;
    }
}
