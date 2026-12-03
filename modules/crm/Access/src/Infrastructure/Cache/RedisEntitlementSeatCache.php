<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Cache;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Domain\Contracts\AppSeatProjectionRepository;
use Illuminate\Redis\Connections\Connection;

/**
 * Redis Cluster cache for `EntitlementSnapshot v2` (`< 16 KiB`) and `pool_epoch`-versioned
 * seat custody proofs under single hash-tag `{ent:<accountId>}` (`ADR-N20`, `ADR-N39`, `S04`).
 *
 * Key layout (zero `CROSSSLOT` errors in Redis Cluster):
 * - `{ent:<accountId>}:snapshot:v2` -> Signed compact `EntitlementSnapshot v2` JSON (TTL `900s` = `stale_until`)
 * - `{ent:<accountId>}:seats:<pool_epoch>` -> Hash mapping `"<userId>:<slotKey>"` to custody record JSON
 *
 * Strictly enforces `S04`: every write asserts outside any open DB transaction via `$transactionGuard`.
 *
 * @phpstan-import-type AppSeatAssignmentRecord from AppSeatProjectionRepository
 */
final readonly class RedisEntitlementSeatCache
{
    public const int SNAPSHOT_TTL_SECONDS = 900;
    public const int SEAT_HASH_TTL_SECONDS = 900;

    /**
     * @param ?Closure(): void $transactionGuard Must throw when any DB transaction is open (`S04`)
     */
    public function __construct(
        private Connection $redis,
        private ?Closure $transactionGuard = null,
    ) {}

    public static function hashTag(string $accountId): string
    {
        return sprintf('{ent:%s}', $accountId);
    }

    public static function snapshotKey(string $accountId): string
    {
        return self::hashTag($accountId).':snapshot:v2';
    }

    public static function seatsHashKey(string $accountId, int $poolEpoch): string
    {
        return sprintf('%s:seats:%d', self::hashTag($accountId), $poolEpoch);
    }

    public static function seatField(string $userId, string $slotKey): string
    {
        return $userId.':'.$slotKey;
    }

    /**
     * Stores a signed `EntitlementSnapshot v2` JSON document strictly outside DB transactions (`Tx0-post`).
     */
    public function putSignedSnapshot(string $accountId, string $signedSnapshotJson, int $ttlSeconds = self::SNAPSHOT_TTL_SECONDS): void
    {
        $this->assertOutsideTransaction();
        $this->redis->command('SETEX', [self::snapshotKey($accountId), max(1, $ttlSeconds), $signedSnapshotJson]);
    }

    public function getSignedSnapshot(string $accountId): ?string
    {
        $raw = $this->redis->command('GET', [self::snapshotKey($accountId)]);

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    /**
     * Warms `{ent:<accountId>}:seats:<pool_epoch>` after `Tx1` COMMIT (`Tx0-post`, `S04`).
     *
     * @param list<AppSeatAssignmentRecord> $liveAssignments
     */
    public function warmSeatEpoch(
        string $accountId,
        int $poolEpoch,
        array $liveAssignments,
        int $ttlSeconds = self::SEAT_HASH_TTL_SECONDS,
    ): void {
        $this->assertOutsideTransaction();

        $hashKey = self::seatsHashKey($accountId, $poolEpoch);
        foreach ($liveAssignments as $seat) {
            $encoded = json_encode([
                'id' => $seat['id'],
                'account_id' => $seat['account_id'],
                'cp_allocation_id' => $seat['cp_allocation_id'],
                'slot_key' => $seat['slot_key'],
                'user_id' => $seat['user_id'],
                'seat_ordinal' => $seat['seat_ordinal'],
                'status' => $seat['status'],
                'is_pinned' => $seat['is_pinned'],
                'custody_proof_hex' => bin2hex($seat['custody_proof']),
                'signing_kid' => $seat['signing_kid'],
                'pool_epoch' => $seat['pool_epoch'],
                'assigned_by' => $seat['assigned_by'],
                'assigned_at' => $seat['assigned_at'],
                'revoked_at' => $seat['revoked_at'],
                'updated_at' => $seat['updated_at'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $this->redis->command('HSET', [$hashKey, self::seatField($seat['user_id'], $seat['slot_key']), $encoded]);
        }

        if ($liveAssignments !== []) {
            $this->redis->command('EXPIRE', [$hashKey, max(1, $ttlSeconds)]);
        }
    }

    /**
     * Reads a cached seat assignment for `(accountId, userId, slotKey, poolEpoch)` from Redis.
     *
     * @return AppSeatAssignmentRecord|null
     */
    public function getSeat(string $accountId, string $userId, string $slotKey, int $poolEpoch): ?array
    {
        $raw = $this->redis->command('HGET', [
            self::seatsHashKey($accountId, $poolEpoch),
            self::seatField($userId, $slotKey),
        ]);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($decoded) || !is_string($decoded['custody_proof_hex'] ?? null)) {
            return null;
        }

        $proofBin = hex2bin($decoded['custody_proof_hex']);
        if (!is_string($proofBin) || strlen($proofBin) !== 64) {
            return null;
        }

        return [
            'id' => (string) $decoded['id'],
            'account_id' => (string) $decoded['account_id'],
            'cp_allocation_id' => (string) $decoded['cp_allocation_id'],
            'slot_key' => (string) $decoded['slot_key'],
            'user_id' => (string) $decoded['user_id'],
            'seat_ordinal' => (int) $decoded['seat_ordinal'],
            'status' => (string) $decoded['status'],
            'is_pinned' => (bool) $decoded['is_pinned'],
            'custody_proof' => $proofBin,
            'signing_kid' => (string) $decoded['signing_kid'],
            'pool_epoch' => (int) $decoded['pool_epoch'],
            'assigned_by' => (string) $decoded['assigned_by'],
            'assigned_at' => (string) $decoded['assigned_at'],
            'revoked_at' => isset($decoded['revoked_at']) ? (string) $decoded['revoked_at'] : null,
            'updated_at' => (string) $decoded['updated_at'],
        ];
    }

    private function assertOutsideTransaction(): void
    {
        if ($this->transactionGuard === null) {
            return;
        }

        try {
            ($this->transactionGuard)();
        } catch (DomainProblem $problem) {
            throw $problem;
        } catch (\Throwable $error) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'access.external_io_in_transaction',
                detail: 'S04 violation: Redis entitlement seat cache write attempted inside an open DB transaction.',
                httpStatusOverride: 500,
                previous: $error,
            );
        }
    }
}
