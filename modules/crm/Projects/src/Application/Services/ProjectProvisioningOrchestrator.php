<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectWorkspaceProvisioner;
use FlexCrm\Modules\Projects\Domain\Entities\Project;

/**
 * Coordinates idempotent out-of-transaction Wire provisioning (`S04`, `S05`, `CF-14`) across:
 * 1. `files.drives.ensure_entity_drive`
 * 2. `messenger.spaces.ensure_project_space`
 * 3. `feed.groups.ensure_project_group`
 *
 * Requires caller remaining deadline budget `>= 201ms` (`WireDeadlineBudget::CALLER_MIN_MS`)
 * without `clamp(30, 150)`. Transitions `provisioning_state` to `'ready'` upon 3/3 success.
 */
final readonly class ProjectProvisioningOrchestrator
{
    public const int MIN_CALLER_BUDGET_MS = 201;

    /** @var list<string> */
    public const array DEFAULT_DRIVE_SEED_FOLDERS = [
        'Документы',
        'Таблицы',
        'Материалы задач',
        'Внешний доступ',
    ];

    public function __construct(
        private ProjectWorkspaceProvisioner $provisioner,
        private ProjectRepository $projects,
    ) {}

    /**
     * @param list<string> $memberUserIds
     * @param list<string> $seedFolders
     * @return array{
     *     project_id: string,
     *     provisioning_state: string,
     *     drive: array{drive_id: string, root_node_id: string},
     *     chat: array{space_id: string, created: bool},
     *     feed: array{group_id: string, created: bool}
     * }
     */
    #[\NoDiscard]
    public function provisionWorkspace(
        Project $project,
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $idempotencyKey,
        int $remainingBudgetMs,
        array $memberUserIds = [],
        array $seedFolders = self::DEFAULT_DRIVE_SEED_FOLDERS,
        ?string $traceparent = null,
    ): array {
        if ($remainingBudgetMs < self::MIN_CALLER_BUDGET_MS) {
            throw new DomainProblem(
                ProblemCategory::Timeout,
                'projects.wire_deadline_budget_insufficient',
                sprintf(
                    'Project workspace Wire provisioning requires >= %dms caller budget, got %dms.',
                    self::MIN_CALLER_BUDGET_MS,
                    $remainingBudgetMs,
                ),
                context: [
                    'project_id' => $project->id,
                    'remaining_budget_ms' => $remainingBudgetMs,
                    'required_budget_ms' => self::MIN_CALLER_BUDGET_MS,
                ],
                retryable: true,
                httpStatusOverride: 504,
            );
        }

        $principalUrns = $project->principalGroupUrns();
        $members = $memberUserIds !== [] ? $memberUserIds : [$project->ownerUserId];
        $folders = $seedFolders !== [] ? $seedFolders : self::DEFAULT_DRIVE_SEED_FOLDERS;

        $driveResult = $this->provisioner->ensureEntityDrive(
            project: $project,
            accountId: $accountId,
            actorUserId: $actorUserId,
            operationId: $operationId,
            idempotencyKey: $idempotencyKey.':drive',
            remainingBudgetMs: $remainingBudgetMs,
            seedFolders: $folders,
            principalGroupUrns: $principalUrns,
            traceparent: $traceparent,
        );

        $chatResult = $this->provisioner->ensureProjectSpace(
            project: $project,
            accountId: $accountId,
            actorUserId: $actorUserId,
            operationId: $operationId,
            idempotencyKey: $idempotencyKey.':chat',
            remainingBudgetMs: $remainingBudgetMs,
            memberUserIds: $members,
            principalGroupUrns: $principalUrns,
            traceparent: $traceparent,
        );

        $feedResult = $this->provisioner->ensureProjectFeedGroup(
            project: $project,
            accountId: $accountId,
            actorUserId: $actorUserId,
            operationId: $operationId,
            idempotencyKey: $idempotencyKey.':feed',
            remainingBudgetMs: $remainingBudgetMs,
            initialMemberIds: $members,
            principalGroupUrns: $principalUrns,
            traceparent: $traceparent,
        );

        $this->projects->markProvisioningState($project->id, 'ready');

        return [
            'project_id' => $project->id,
            'provisioning_state' => 'ready',
            'drive' => $driveResult,
            'chat' => $chatResult,
            'feed' => $feedResult,
        ];
    }
}
