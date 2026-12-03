<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\Contracts;

use FlexCrm\Modules\Projects\Domain\Entities\Project;

/**
 * Out-of-transaction Wire provisioning contract (`S04`, `CF-14`) for `Drive`, `Chat`, and `Feed` workspaces.
 */
interface ProjectWorkspaceProvisioner
{
    /**
     * @param list<string> $seedFolders
     * @param array<string, string> $principalGroupUrns
     * @return array{drive_id: string, root_node_id: string}
     */
    #[\NoDiscard]
    public function ensureEntityDrive(
        Project $project,
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $idempotencyKey,
        int $remainingBudgetMs,
        array $seedFolders = [],
        array $principalGroupUrns = [],
        ?string $traceparent = null,
    ): array;

    /**
     * @param list<string> $memberUserIds
     * @param array<string, string> $principalGroupUrns
     * @return array{space_id: string, created: bool}
     */
    #[\NoDiscard]
    public function ensureProjectSpace(
        Project $project,
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $idempotencyKey,
        int $remainingBudgetMs,
        array $memberUserIds = [],
        array $principalGroupUrns = [],
        ?string $traceparent = null,
    ): array;

    /**
     * @param list<string> $initialMemberIds
     * @param array<string, string> $principalGroupUrns
     * @return array{group_id: string, created: bool}
     */
    #[\NoDiscard]
    public function ensureProjectFeedGroup(
        Project $project,
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $idempotencyKey,
        int $remainingBudgetMs,
        array $initialMemberIds = [],
        array $principalGroupUrns = [],
        ?string $traceparent = null,
    ): array;
}
