<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain\Entities;

use InvalidArgumentException;

/**
 * Authoritative Control Plane per-user seat allocation (`entitlements.cp_seat_allocations`, `ADR-N20`, `ADR-N39`).
 *
 * `custodyProof` holds the raw 64-byte Ed25519 signature over:
 * `"seat_custody:v2:" || account_id || ":" || slot_key || ":" || user_id || ":" || assignment_id || ":" || pool_epoch`.
 */
final readonly class SeatAllocation
{
    public const string STATE_RESERVED_LEASE = 'reserved_lease';
    public const string STATE_ACTIVE = 'active';
    public const string STATE_READ_ONLY_EXCESS = 'read_only_excess';
    public const string STATE_RELEASED = 'released';

    /** @var list<string> */
    public const array VALID_STATES = [
        self::STATE_RESERVED_LEASE,
        self::STATE_ACTIVE,
        self::STATE_READ_ONLY_EXCESS,
        self::STATE_RELEASED,
    ];

    /** @var list<string> */
    public const array LIVE_STATES = [
        self::STATE_RESERVED_LEASE,
        self::STATE_ACTIVE,
        self::STATE_READ_ONLY_EXCESS,
    ];

    public const int CUSTODY_PROOF_BYTES = 64;

    public function __construct(
        public string $id,
        public string $poolId,
        public string $accountId,
        public string $slotKey,
        public string $userId,
        public int $seatOrdinal,
        public string $state,
        public bool $isPinned,
        public int $poolEpoch,
        public string $custodyProof,
        public string $signingKid,
        public string $idempotencyKey,
        public ?string $leaseExpiresAt,
        public string $assignedBy,
        public ?string $releasedAt,
        public ?string $releaseReason,
        public string $createdAt,
        public string $updatedAt,
    ) {
        if ($seatOrdinal < 1) {
            throw new InvalidArgumentException('seat_ordinal must be >= 1.');
        }
        if (!in_array($state, self::VALID_STATES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid seat allocation state "%s".', $state));
        }
        if ($poolEpoch < 1) {
            throw new InvalidArgumentException('pool_epoch must be >= 1.');
        }
        if (strlen($custodyProof) !== self::CUSTODY_PROOF_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'custody_proof must be exactly %d raw bytes; got %d.',
                self::CUSTODY_PROOF_BYTES,
                strlen($custodyProof),
            ));
        }
        if ($signingKid === '') {
            throw new InvalidArgumentException('signing_kid must not be empty.');
        }
    }

    public function isLive(): bool
    {
        return in_array($this->state, self::LIVE_STATES, true);
    }

    public function isReadOnlyExcess(): bool
    {
        return $this->state === self::STATE_READ_ONLY_EXCESS;
    }

    /**
     * @param array{
     *     id: string,
     *     pool_id: string,
     *     account_id: string,
     *     slot_key: string,
     *     user_id: string,
     *     seat_ordinal: int,
     *     state: string,
     *     is_pinned: bool,
     *     pool_epoch: int,
     *     custody_proof: string,
     *     signing_kid: string,
     *     idempotency_key: string,
     *     lease_expires_at: ?string,
     *     assigned_by: string,
     *     released_at: ?string,
     *     release_reason: ?string,
     *     created_at: string,
     *     updated_at: string
     * } $record
     */
    public static function fromRecord(array $record): self
    {
        return new self(
            id: $record['id'],
            poolId: $record['pool_id'],
            accountId: $record['account_id'],
            slotKey: $record['slot_key'],
            userId: $record['user_id'],
            seatOrdinal: $record['seat_ordinal'],
            state: $record['state'],
            isPinned: $record['is_pinned'],
            poolEpoch: $record['pool_epoch'],
            custodyProof: $record['custody_proof'],
            signingKid: $record['signing_kid'],
            idempotencyKey: $record['idempotency_key'],
            leaseExpiresAt: $record['lease_expires_at'],
            assignedBy: $record['assigned_by'],
            releasedAt: $record['released_at'],
            releaseReason: $record['release_reason'],
            createdAt: $record['created_at'],
            updatedAt: $record['updated_at'],
        );
    }

    /**
     * @return array{
     *     id: string,
     *     pool_id: string,
     *     account_id: string,
     *     slot_key: string,
     *     user_id: string,
     *     seat_ordinal: int,
     *     state: string,
     *     is_pinned: bool,
     *     pool_epoch: int,
     *     custody_proof: string,
     *     signing_kid: string,
     *     idempotency_key: string,
     *     lease_expires_at: ?string,
     *     assigned_by: string,
     *     released_at: ?string,
     *     release_reason: ?string,
     *     created_at: string,
     *     updated_at: string
     * }
     */
    public function toRecord(): array
    {
        return [
            'id' => $this->id,
            'pool_id' => $this->poolId,
            'account_id' => $this->accountId,
            'slot_key' => $this->slotKey,
            'user_id' => $this->userId,
            'seat_ordinal' => $this->seatOrdinal,
            'state' => $this->state,
            'is_pinned' => $this->isPinned,
            'pool_epoch' => $this->poolEpoch,
            'custody_proof' => $this->custodyProof,
            'signing_kid' => $this->signingKid,
            'idempotency_key' => $this->idempotencyKey,
            'lease_expires_at' => $this->leaseExpiresAt,
            'assigned_by' => $this->assignedBy,
            'released_at' => $this->releasedAt,
            'release_reason' => $this->releaseReason,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
