<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\Contracts;

use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;

interface ProjectRepository
{
    /**
     * Atomically inserts the project, initial owner membership, and `ensure_project_spaces` outbox intent in Tx1.
     *
     * @param array<string, mixed> $outboxPayload
     */
    public function createWithOutbox(
        Project $project,
        ProjectMember $ownerMember,
        string $accountId,
        string $operationId,
        string $idempotencyKey,
        array $outboxPayload,
        ?string $traceparent = null,
    ): Project;

    #[\NoDiscard]
    public function findById(string $projectId): ?Project;

    /**
     * Page projects in the caller's visible companies. An empty company list returns nothing.
     *
     * @param list<string> $companyIds
     * @return list<Project>
     */
    #[\NoDiscard]
    public function listVisible(?string $status = null, ?string $kind = null, int $limit = 50, ?string $afterId = null, array $companyIds = []): array;

    /**
     * @param array<string, mixed> $outboxPayload
     */
    public function updateWithOutbox(
        Project $updated,
        int $expectedVersion,
        string $accountId,
        string $operationId,
        string $idempotencyKey,
        string $eventType,
        array $outboxPayload,
        ?string $traceparent = null,
    ): Project;

    /**
     * Atomically bumps `acl_epoch`, runs any coupled child-table mutation (`$inTxMutation`),
     * and appends an outbox record inside a single PG transaction (`Tx1`).
     *
     * @param callable(int): array<string, mixed> $payloadBuilder Receives the new `acl_epoch`
     * @param (callable(): void)|null $inTxMutation
     */
    public function bumpAclEpochWithOutbox(
        string $projectId,
        string $accountId,
        string $operationId,
        string $idempotencyKey,
        string $eventType,
        callable $payloadBuilder,
        ?string $traceparent = null,
        ?callable $inTxMutation = null,
    ): Project;

    /** The ready transition requires leased outbox and owner receipts in worker TX2. */
    public function markProvisioningState(string $projectId, string $provisioningState): void;
}
