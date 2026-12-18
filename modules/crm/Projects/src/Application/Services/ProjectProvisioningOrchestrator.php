<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Services;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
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
 * and returns receipts to the worker. Only the leased TX2 may mark the project ready.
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

    /**
     * @param (Closure(): int)|null $nowNs
     */
    public function __construct(
        private ProjectWorkspaceProvisioner $provisioner,
        private ProjectRepository $projects,
        private ?Closure $nowNs = null,
        /** @var (Closure(object): ProjectWorkspaceProvisioner)|null */
        private ?Closure $forLease = null,
    ) {}

    /**
     * @param list<string> $memberUserIds
     * @param list<string> $seedFolders
     * @return array{
     *     project_id: string,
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
        array $children = [],
        ?object $lease = null,
    ): array {
        $provisioner = $lease !== null && $this->forLease !== null ? ($this->forLease)($lease) : $this->provisioner;
        $clock = $this->nowNs ?? static fn (): int => (int) hrtime(true);
        $deadlineNs = $clock() + max(0, $remainingBudgetMs) * 1_000_000;

        $driveBudgetMs = $this->requireRemainingBudgetMs($project->id, $deadlineNs, $clock);

        $principalUrns = $project->principalGroupUrns();
        $members = $memberUserIds !== [] ? $memberUserIds : [$project->ownerUserId];
        $folders = $seedFolders !== [] ? $seedFolders : self::DEFAULT_DRIVE_SEED_FOLDERS;

        $driveResult = $provisioner->ensureEntityDrive(
            project: $project,
            accountId: $accountId,
            actorUserId: $actorUserId,
            operationId: $children['files'] ?? $operationId,
            idempotencyKey: $children['files'] ?? $idempotencyKey.':drive',
            remainingBudgetMs: $driveBudgetMs,
            seedFolders: $folders,
            principalGroupUrns: $principalUrns,
            traceparent: $traceparent,
        );

        if (!self::uuid($driveResult['drive_id'] ?? null) || !self::uuid($driveResult['root_node_id'] ?? null)
            || $driveResult['drive_id'] === $driveResult['root_node_id']
            || in_array($project->id, [$driveResult['drive_id'], $driveResult['root_node_id']], true)) {
            throw self::incomplete('files');
        }

        $chatBudgetMs = $this->requireRemainingBudgetMs($project->id, $deadlineNs, $clock);

        $chatResult = $provisioner->ensureProjectSpace(
            project: $project,
            accountId: $accountId,
            actorUserId: $actorUserId,
            operationId: $children['messenger'] ?? $operationId,
            idempotencyKey: $children['messenger'] ?? $idempotencyKey.':chat',
            remainingBudgetMs: $chatBudgetMs,
            memberUserIds: $members,
            principalGroupUrns: $principalUrns,
            traceparent: $traceparent,
        );

        if (!UuidV7::isValid($chatResult['space_id'] ?? '') || !is_bool($chatResult['created'] ?? null)
            || $chatResult['space_id'] === $project->id) {
            throw self::incomplete('messenger');
        }

        $feedBudgetMs = $this->requireRemainingBudgetMs($project->id, $deadlineNs, $clock);

        $feedResult = $provisioner->ensureProjectFeedGroup(
            project: $project,
            accountId: $accountId,
            actorUserId: $actorUserId,
            operationId: $children['feed'] ?? $operationId,
            idempotencyKey: $children['feed'] ?? $idempotencyKey.':feed',
            remainingBudgetMs: $feedBudgetMs,
            initialMemberIds: $members,
            principalGroupUrns: $principalUrns,
            traceparent: $traceparent,
        );

        if (!UuidV7::isValid($feedResult['group_id'] ?? '') || !is_bool($feedResult['created'] ?? null)
            || in_array($feedResult['group_id'], [$project->id, $chatResult['space_id']], true)) {
            throw self::incomplete('feed');
        }

        return [
            'project_id' => $project->id,
            'drive' => $driveResult,
            'chat' => $chatResult,
            'feed' => $feedResult,
        ];
    }

    private static function uuid(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[457][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $id) === 1;
    }

    public static function incomplete(string $cell): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Unavailable, 'projects.receipt_incomplete', 'The resource receipt is incomplete.',
            context: ['outcome' => 'unknown', 'cell' => $cell], retryable: true);
    }

    /**
     * @param Closure(): int $clock
     */
    private function requireRemainingBudgetMs(string $projectId, int $deadlineNs, Closure $clock): int
    {
        $leftMs = max(0, intdiv($deadlineNs - $clock(), 1_000_000));
        if ($leftMs < self::MIN_CALLER_BUDGET_MS) {
            throw new DomainProblem(
                ProblemCategory::Timeout,
                'projects.wire_deadline_budget_insufficient',
                sprintf(
                    'Project workspace Wire provisioning requires >= %dms caller budget, got %dms.',
                    self::MIN_CALLER_BUDGET_MS,
                    $leftMs,
                ),
                context: [
                    'project_id' => $projectId,
                    'remaining_budget_ms' => $leftMs,
                    'required_budget_ms' => self::MIN_CALLER_BUDGET_MS,
                ],
                retryable: true,
                httpStatusOverride: 504,
            );
        }

        return $leftMs;
    }
}
