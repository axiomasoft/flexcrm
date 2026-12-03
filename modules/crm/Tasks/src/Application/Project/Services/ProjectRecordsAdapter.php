<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Project\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;

final readonly class ProjectRecordsAdapter implements ProjectRecords
{
    public function __construct(private PlanningRecordService $service) {}

    public function pageProjects(?string $after = null): array
    {
        return $this->run(fn (): array => $this->service->page(PlanningResource::Project, $after));
    }

    public function readProject(string $id): array
    {
        return $this->run(fn (): array => $this->service->read(PlanningResource::Project, $id));
    }

    public function createProject(array $fields): string
    {
        return $this->run(fn (): string => $this->service->create(PlanningResource::Project, $fields));
    }

    public function updateProject(string $id, array $fields): void
    {
        $this->run(function () use ($id, $fields): void {
            $this->service->update(PlanningResource::Project, $id, $fields);
        });
    }

    public function deleteProject(string $id): void
    {
        $this->run(function () use ($id): void {
            $this->service->delete(PlanningResource::Project, $id);
        });
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function run(callable $work): mixed
    {
        try {
            return $work();
        } catch (TaskRuleViolation $failure) {
            $category = match ($failure->status) {
                402 => ProblemCategory::EntitlementRequired,
                403 => ProblemCategory::Authorization,
                404 => ProblemCategory::NotFound,
                409 => ProblemCategory::Conflict,
                default => ProblemCategory::Validation,
            };
            $reason = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', $failure->errorCode) ?? 'error');
            $reason = trim($reason, '_');
            if (strlen($reason) < 2 || strlen($reason) > 64 || !preg_match('/\A[a-z]/', $reason)) {
                $reason = 'rule_violation';
            }

            throw new DomainProblem(
                category: $category,
                errorCode: 'tasks.'.$reason,
                detail: $failure->getMessage(),
                retryable: $failure->retryable,
                httpStatusOverride: $failure->status,
                legacyCode: $failure->errorCode,
                previous: $failure,
            );
        }
    }
}
