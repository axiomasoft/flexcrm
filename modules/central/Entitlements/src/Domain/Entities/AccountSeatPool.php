<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain\Entities;

use InvalidArgumentException;

/**
 * Authoritative Control Plane seat pool aggregate (`entitlements.cp_account_seat_pools`, `ADR-N20`, `ADR-N39`).
 */
final readonly class AccountSeatPool
{
    public const string STATE_ACTIVE = 'active';
    public const string STATE_GRACE_OVER_QUOTA = 'grace_over_quota';
    public const string STATE_OVER_QUOTA_ENFORCED = 'over_quota_enforced';
    public const string STATE_SUSPENDED_UNPAID = 'suspended_unpaid';

    /** @var list<string> */
    public const array VALID_STATES = [
        self::STATE_ACTIVE,
        self::STATE_GRACE_OVER_QUOTA,
        self::STATE_OVER_QUOTA_ENFORCED,
        self::STATE_SUSPENDED_UNPAID,
    ];

    public const string SLOT_PATTERN = '/\A(?:plan:base|app:[a-z][a-z0-9_]{1,47})\z/';

    public function __construct(
        public string $id,
        public string $accountId,
        public ?string $trfSpaceId,
        public string $slotKey,
        public string $editionCode,
        public string $licensingMode,
        public string $seatDependency,
        public int $purchasedSeats,
        public int $minCommittedSeats,
        public int $assignedSeats,
        public int $graceExcessSeats,
        public string $poolState,
        public ?string $graceStartedAt,
        public ?string $graceEndsAt,
        public int $poolEpoch,
        public string $updatedAt,
    ) {
        if (preg_match(self::SLOT_PATTERN, $slotKey) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid seat pool slot_key "%s".', $slotKey));
        }
        if (!in_array($poolState, self::VALID_STATES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid pool_state "%s".', $poolState));
        }
        if ($purchasedSeats < 0 || $minCommittedSeats < 0 || $assignedSeats < 0 || $graceExcessSeats < 0) {
            throw new InvalidArgumentException('Seat pool counts must be non-negative integers.');
        }
        if ($assignedSeats > $purchasedSeats + $graceExcessSeats) {
            throw new InvalidArgumentException(sprintf(
                'Seat pool capacity invariant violated: assigned(%d) > purchased(%d) + grace_excess(%d).',
                $assignedSeats,
                $purchasedSeats,
                $graceExcessSeats,
            ));
        }
        if ($poolEpoch < 1) {
            throw new InvalidArgumentException('Seat pool pool_epoch must be >= 1.');
        }
    }

    public function requiresBaseSeat(): bool
    {
        return $this->seatDependency === 'requires_base_seat' && $this->slotKey !== 'plan:base';
    }

    public function isAssignable(): bool
    {
        return $this->poolState === self::STATE_ACTIVE;
    }

    public function hasAvailableCapacity(): bool
    {
        return $this->assignedSeats < $this->purchasedSeats;
    }

    public function allowsTransfer(): bool
    {
        return in_array($this->poolState, [
            self::STATE_ACTIVE,
            self::STATE_GRACE_OVER_QUOTA,
            self::STATE_OVER_QUOTA_ENFORCED,
        ], true);
    }

    /**
     * @param array{
     *     id: string,
     *     account_id: string,
     *     trf_space_id: ?string,
     *     slot_key: string,
     *     edition_code: string,
     *     licensing_mode: string,
     *     seat_dependency: string,
     *     purchased_seats: int,
     *     min_committed_seats: int,
     *     assigned_seats: int,
     *     grace_excess_seats: int,
     *     pool_state: string,
     *     grace_started_at: ?string,
     *     grace_ends_at: ?string,
     *     pool_epoch: int,
     *     updated_at: string
     * } $record
     */
    public static function fromRecord(array $record): self
    {
        return new self(
            id: $record['id'],
            accountId: $record['account_id'],
            trfSpaceId: $record['trf_space_id'],
            slotKey: $record['slot_key'],
            editionCode: $record['edition_code'],
            licensingMode: $record['licensing_mode'],
            seatDependency: $record['seat_dependency'],
            purchasedSeats: $record['purchased_seats'],
            minCommittedSeats: $record['min_committed_seats'],
            assignedSeats: $record['assigned_seats'],
            graceExcessSeats: $record['grace_excess_seats'],
            poolState: $record['pool_state'],
            graceStartedAt: $record['grace_started_at'],
            graceEndsAt: $record['grace_ends_at'],
            poolEpoch: $record['pool_epoch'],
            updatedAt: $record['updated_at'],
        );
    }

    /**
     * @return array{
     *     id: string,
     *     account_id: string,
     *     trf_space_id: ?string,
     *     slot_key: string,
     *     edition_code: string,
     *     licensing_mode: string,
     *     seat_dependency: string,
     *     purchased_seats: int,
     *     min_committed_seats: int,
     *     assigned_seats: int,
     *     grace_excess_seats: int,
     *     pool_state: string,
     *     grace_started_at: ?string,
     *     grace_ends_at: ?string,
     *     pool_epoch: int,
     *     updated_at: string
     * }
     */
    public function toRecord(): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->accountId,
            'trf_space_id' => $this->trfSpaceId,
            'slot_key' => $this->slotKey,
            'edition_code' => $this->editionCode,
            'licensing_mode' => $this->licensingMode,
            'seat_dependency' => $this->seatDependency,
            'purchased_seats' => $this->purchasedSeats,
            'min_committed_seats' => $this->minCommittedSeats,
            'assigned_seats' => $this->assignedSeats,
            'grace_excess_seats' => $this->graceExcessSeats,
            'pool_state' => $this->poolState,
            'grace_started_at' => $this->graceStartedAt,
            'grace_ends_at' => $this->graceEndsAt,
            'pool_epoch' => $this->poolEpoch,
            'updated_at' => $this->updatedAt,
        ];
    }
}
