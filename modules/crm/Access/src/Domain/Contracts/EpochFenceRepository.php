<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Contracts;

/**
 * Persistence contract for `access.acc_account_epochs`, `access.acc_subject_epochs`,
 * and `access.verify_epoch_fence_v1` (`ADR-N16`, `S07`, `S11`).
 *
 * @phpstan-type EpochVectorRecord array{
 *     rev_epoch: int,
 *     policy_epoch: int,
 *     role_epoch: int,
 *     app_seat_epoch: int,
 *     catalog_hash: string
 * }
 * @phpstan-type EpochFenceVerification array{
 *     matched: bool,
 *     actual_rev: int,
 *     actual_policy: int,
 *     actual_role: int,
 *     actual_app_seat: int,
 *     actual_role_id: ?string,
 *     stale_dimension: ?string
 * }
 */
interface EpochFenceRepository
{
    /**
     * @return EpochVectorRecord|null
     */
    public function readVector(string $accountId, string $actorId): ?array;

    /**
     * Verifies all 4 epochs and active role inside `Tx1` via `access.verify_epoch_fence_v1`.
     *
     * @return EpochFenceVerification
     */
    public function verifyEpochFence(
        string $accountId,
        string $companyId,
        string $actorId,
        ?string $activeRoleId,
        int $revEpoch,
        int $policyEpoch,
        int $roleEpoch,
        int $appSeatEpoch,
        ?string $sessionId = null,
    ): array;

    public function ensureAccountEpoch(string $accountId, string $catalogHash): void;

    public function ensureSubjectEpoch(string $accountId, string $actorId): void;

    public function bumpPolicyEpoch(string $accountId, ?string $catalogHash = null): int;

    public function bumpRevEpoch(string $accountId, string $actorId): int;

    public function bumpRoleEpoch(string $accountId, string $actorId): int;

    public function bumpAppSeatEpoch(string $accountId, string $actorId): int;
}
