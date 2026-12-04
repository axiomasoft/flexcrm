<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\LegalHold;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;

interface LegalHoldRepository
{
    /** @param list<string> $nodes An empty list selects the entire drive. */
    public function blocksDeletion(string $company, string $drive, array $nodes): bool;

    public function place(ScopeContext $scope, LegalHoldPlacement $hold): string;

    /**
     * Atomically verifies and consumes a single-use HITL confirmation ticket (`at1:`)
     * bound to account, actor, operation, JCS payload digest, and expiry.
     */
    #[\NoDiscard]
    public function verifyAndConsumeConfirmation(
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $payloadDigest,
        string $confirmationToken,
        DateTimeImmutable $now,
    ): bool;

    /**
     * Places a 402-FZ / litigation / audit hold into `files.legal_holds` (`files.legal_hold.place`)
     * with 7d JCS idempotency and transactional outbox (`files.legal_hold.placed.v1`).
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function placeHold(
        string $accountId,
        string $companyId,
        string $scopeType,
        string $scopeId,
        string $holdCategory,
        string $legalBasisCode,
        string $reason,
        string $placedByUserId,
        ?DateTimeImmutable $retainUntil = null,
        ?string $externalRef = null,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array;

    /**
     * Evaluates up to 500 targets in 1 Read CTE (`<= 8 ms`).
     *
     * @param list<array{target_type: string, target_id: string}> $targets
     * @return array<string, array{held: bool, hold_ids: list<string>, hold_categories: list<string>, max_retain_until: ?string}>
     */
    #[\NoDiscard]
    public function evaluateBatch(string $accountId, string $companyId, array $targets): array;

    /**
     * @return ?array<string, mixed>
     */
    #[\NoDiscard]
    public function findHoldById(string $accountId, string $companyId, string $holdId): ?array;

    /**
     * Releases an active hold enforcing 4-eyes SoD (`released_by_user_id <> placed_by_user_id`
     * and `dual_control_approver_id <> released_by_user_id`), 24h JCS idempotency,
     * and transactional outbox (`files.legal_hold.released.v1`).
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function releaseHold(
        string $accountId,
        string $companyId,
        string $holdId,
        string $releasedByUserId,
        string $dualControlApproverId,
        string $releaseReason,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array;
}
