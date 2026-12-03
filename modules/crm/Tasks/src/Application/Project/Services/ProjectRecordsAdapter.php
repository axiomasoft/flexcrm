<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Project\Services;

use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;

final readonly class ProjectRecordsAdapter implements ProjectRecords
{
    public function __construct(private PlanningRecordService $service) {}

    public function pageProjects(?string $after = null): array
    {
        return $this->service->page(PlanningResource::Project, $after);
    }

    public function readProject(string $id): array
    {
        return $this->service->read(PlanningResource::Project, $id);
    }

    public function createProject(array $fields): string
    {
        return $this->service->create(PlanningResource::Project, $fields);
    }

    public function updateProject(string $id, array $fields): void
    {
        $this->service->update(PlanningResource::Project, $id, $fields);
    }

    public function deleteProject(string $id): void
    {
        $this->service->delete(PlanningResource::Project, $id);
    }
}
