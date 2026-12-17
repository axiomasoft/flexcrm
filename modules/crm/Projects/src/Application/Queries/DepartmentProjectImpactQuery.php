<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectDepartmentBindingRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectMemberRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Services\ProjectAccessEvaluator;
use LogicException;

final readonly class DepartmentProjectImpactQuery
{
    public function __construct(
        private ScopedDatabasePort $database,
        private ProjectRepository $projects,
        private ProjectDepartmentBindingRepository $departments,
        private ProjectMemberRepository $members,
        private ProjectAccessEvaluator $evaluator,
    ) {}

    /** Only the authorized reader uses the returned path, inside its own tenant transaction. */
    public function readFacts(string $id, array $paths): array
    {
        $scope = $this->database->scope();
        $bindings = $this->departments->listByProject($id);
        $project = $this->projects->findById($id);
        if ($project !== null && $project->companyId !== $scope->scopeId) {
            throw new LogicException('Project company mismatch.');
        }

        return self::facts($scope->scopeId, $project?->ownerUserId, $bindings, $paths);
    }

    /**
     * @param array{actor:string,paths:array,allows:Closure} $operator
     * @param array<string,list<array{array,array}>> $users Separate before/after pairs per role
     * @return array{lost:list<string>,versions:array}
     */
    public function project(array $operator, array $users, Closure $acl): array
    {
        $db = $this->database->connection();
        $company = $this->database->scope()->scopeId;
        // A locking SELECT would also apply UPDATE USING, hiding readable legal_hold rows.
        // The outer SERIALIZABLE transaction fixes the snapshot for all owner reads.
        $ids = $db->table('projects.projects')->useWritePdo()->where('company_id', $company)
            ->orderBy('id')->pluck('id')->all();
        $entries = $acl($ids);
        $versions = [];
        $lost = [];
        foreach ($ids as $id) {
            $project = $this->projects->findById($id);
            if ($project === null || $project->companyId !== $company) {
                throw new LogicException('Project snapshot changed.');
            }
            $bindings = $this->departments->listByProject($id);
            $rules = $entries[$id] ?? [];
            if (!$this->allowed($project, $bindings, $operator, $rules)) {
                continue;
            }

            $revisions = [];
            foreach (['project_department_bindings', 'project_members'] as $table) {
                $query = $db->table('projects.'.$table)->useWritePdo()->where('company_id', $company)->where('project_id', $id);
                if ($table === 'project_members') {
                    $query->whereIn('user_id', [$operator['actor'], ...array_keys($users)]);
                }
                $revisions[$table] = $query->orderBy('id')->lock('FOR SHARE NOWAIT')
                    ->selectRaw('xmin::text as revision')->pluck('revision')->all();
            }
            $versions[$id] = [$project->version, $project->aclEpoch, $revisions, array_column($rules, 'revision')];
            foreach ($users as $roles) {
                $before = $after = false;
                foreach ($roles as [$old, $new]) {
                    $before = $this->allowed($project, $bindings, $old, $rules) || $before;
                    $after = $this->allowed($project, $bindings, $new, $rules) || $after;
                }
                if ($before && !$after) {
                    $lost[] = $id;
                    break;
                }
            }
        }

        return ['lost' => $lost, 'versions' => $versions];
    }

    private function allowed(Project $project, array $bindings, array $role, array $acl): bool
    {
        $member = $this->members->findMember($project->id, $role['actor']);
        if ($member !== null && $member->companyId !== $project->companyId) {
            throw new LogicException('Project member company mismatch.');
        }
        [$facts, $path] = self::facts($project->companyId, $project->ownerUserId, $bindings, $role['paths']);
        $allowed = ($role['allows'])($facts, $acl);

        return $this->evaluator->evaluateForDepartment($project, $role['actor'], [$project->companyId],
            ['plan:base'], $path, $member, $bindings, $allowed)['allowed'];
    }

    private static function facts(string $company, ?string $owner, array $bindings, array $paths): array
    {
        $facts = ['company_id' => $company, 'owner_id' => $owner, 'department_id' => null];
        ksort($paths, SORT_STRING);
        foreach ($bindings as $binding) {
            if ($binding->companyId !== $company) {
                throw new LogicException('Project binding company mismatch.');
            }
            foreach ($paths as $id => $path) {
                if ($binding->matchesActorDepartment($path)) {
                    $facts['department_id'] = $id;
                    $facts['department_ancestors'] = [$id];

                    return [$facts, $path];
                }
            }
        }

        return [$facts, null];
    }
}
