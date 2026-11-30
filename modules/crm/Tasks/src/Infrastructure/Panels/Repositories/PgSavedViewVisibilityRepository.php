<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Panels\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\AccessControl\Application\Ports\ResourceAclRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\SixStageAccessPipeline;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentRepositoryPort;
use FlexCrm\Modules\Tasks\Application\SavedView\SavedViewVisibilityPort;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewVisibility;
use LogicException;

final readonly class PgSavedViewVisibilityRepository implements SavedViewVisibilityPort
{
    public function __construct(
        private ScopedDatabasePort $database,
        private DepartmentRepositoryPort $departments,
        private ResourceAclRepositoryPort $groups,
    ) {}

    public function resolve(PreparedAuthorization $authorization, SavedViewTarget $target): SavedViewVisibility
    {
        SixStageAccessPipeline::assertOutsideTransaction($authorization->connection);
        $tree = $authorization->dataScope === 'department_tree' && count($authorization->departmentPlan['ids'] ?? []) > 500;
        $group = $target === SavedViewTarget::Task && ($authorization->condition['include_member_of_group'] ?? false) === true;
        if (!$tree && !$group) {
            return new SavedViewVisibility();
        }

        return $this->database->run(function () use ($authorization, $tree, $group): SavedViewVisibility {
            $db = $this->database->connection();
            $scope = $this->database->scope();
            $company = $authorization->companyId;
            if ($db !== $authorization->connection || $scope->accountId !== $authorization->accountId
                || $scope->scopeId !== $company || $scope->actorId !== $authorization->actorId) {
                throw new LogicException('Saved view visibility requires the same admitted company scope.');
            }
            $paths = [];
            if ($tree) {
                foreach ($authorization->departmentPlan['roots'] ?? [] as $root) {
                    $department = $this->departments->findById($company, $root);
                    if ($department !== null) {
                        $paths[] = $department->path;
                    }
                }
            }
            $memberships = [];
            if ($group) {
                $candidates = $db->table('tasks.tsk_projects')->where('company_id', $company)
                    ->whereNotNull('group_id')->distinct()->pluck('group_id')->all();
                $memberships = $this->groups->fetchActorGroupsByCompany($db, $authorization->actorId, $candidates)[$company] ?? [];
            }

            return new SavedViewVisibility($paths, $memberships);
        });
    }
}
