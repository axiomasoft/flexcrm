<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Project\Actions;

use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Tasks\Application\Project\Ports\PlanningRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Contracts\TasksVerticalRegistryContract;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;

final readonly class RegisterVerticalTaskTypeAction implements TasksVerticalRegistryContract
{
    public function __construct(private AccessPipelinePort $access, private PlanningRepository $records) {}

    public function registerTaskType(string $verticalKey, string $slug, ?string $parentTypeId = null): string
    {
        $pattern = '/\A[a-z][a-z0-9_]{0,62}\z/';
        if (preg_match($pattern, $verticalKey) !== 1 || preg_match($pattern, $slug) !== 1
            || ($parentTypeId !== null && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $parentTypeId) !== 1)) {
            throw TaskRuleViolation::invalidInput('Invalid vertical task type.', 'validation_failed');
        }
        $grant = $this->access->prepare('tsk.project.manage', [], feature: TaskAccess::FEATURE, input: []);

        return $this->access->execute($grant, fn (): string => $this->records->registerVerticalType(
            $grant->companyId, $verticalKey, 'ext.'.$verticalKey.'.'.$slug, $parentTypeId,
        ));
    }
}
