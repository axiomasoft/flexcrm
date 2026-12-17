<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Access\Application\Data\DepartmentImpactEvidence;
use FlexCrm\Modules\Access\Application\Queries\DepartmentImpactQuery;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentImpactChange;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentImpactResult;
use FlexCrm\Modules\Organization\Contracts\DepartmentImpact;
use FlexCrm\Modules\Projects\Application\Queries\DepartmentProjectImpactQuery;
use FlexCrm\Modules\Tasks\Application\Queries\DepartmentTaskImpactQuery;
use FlexCrm\Modules\Tasks\Application\Task\Actions\ListTasksAction;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use PDOException;

final readonly class DepartmentImpactProjection implements DepartmentImpact
{
    public function __construct(
        private ScopedDatabasePort $database,
        private DepartmentImpactQuery $access,
        private DepartmentProjectImpactQuery $projects,
        private DepartmentTaskImpactQuery $tasks,
        private JcsCanonicalizer $canonical,
    ) {}

    #[\NoDiscard]
    public function project(AccessProof $operator, DepartmentImpactChange $serverDelta): DepartmentImpactResult
    {
        $permission = match ($serverDelta->change) {
            'close' => 'org.department.delete',
            'move', 'reassign' => 'org.department.edit',
            default => throw FlexCrmAccessContext::inactive(),
        };
        if (!$this->database->isActive() || !$operator->allows('org.department.view') || !$operator->allows($permission)) {
            throw FlexCrmAccessContext::inactive();
        }
        $db = $this->database->connection();
        $pdo = $db->getRawPdo();
        // Existing membership locks cannot fence new grants, bindings, or ACL rows.
        if (!$pdo?->inTransaction() || $db->scalar('SHOW transaction_isolation', [], false) !== 'serializable') {
            throw FlexCrmAccessContext::inactive();
        }
        $state = $this->access->resolve($operator, $serverDelta);
        $actor = $state['operator'];
        $versions = [$state['version'], $operator->policyEpoch(), $operator->orgEpoch(), $actor->versions];
        $users = [];
        foreach ($state['users'] as $user => $roles) {
            foreach ($roles as [$old, $new]) {
                $users[$user][] = [self::projectContext($old), self::projectContext($new)];
                $versions[] = $old->versions;
            }
        }

        $projects = ['lost' => [], 'versions' => []];
        if (($state['features']->{'projects.core.enabled'} ?? false) === true
            && $actor->fields('projects.project.view', ['projectId'])->mode('projectId')->covers(FieldPolicyMode::ReadOnly)) {
            $projects = $this->visibleProjects($actor, $users);
        }
        $tasks = [];
        if (($state['features']->{TaskAccess::FEATURE} ?? false) === true) {
            $tasks = $this->tasks->unassigned(
                $serverDelta->affectedDepartmentIds(), $actor->fields('tsk.task.view', ListTasksAction::FIELDS),
                fn (array $row): bool => $actor->allows('tsk.task.view', $row, $this->access->acl('tsk_task', [$row['id']])[$row['id']] ?? []),
            );
        }
        if ($db->getRawPdo() !== $pdo || !$pdo->inTransaction()) {
            throw FlexCrmAccessContext::inactive();
        }
        $permissions = $projects['lost'] === [] ? [] : ['projects.project.view'];
        $visible = [$projects['lost'], $tasks, $permissions];
        $digest = hash('sha256', $this->canonical->canonicalize(json_encode(
            [$serverDelta->change, $serverDelta->versions(), $visible, $versions, $projects['versions']], JSON_THROW_ON_ERROR,
        ), zeroFloat: true));

        return new DepartmentImpactResult($projects['lost'], array_keys($tasks), $permissions, $digest);
    }

    /** Restrict RLS to one verified path of this operator per pass. The employee is never installed. */
    private function visibleProjects(DepartmentImpactEvidence $actor, array $users): array
    {
        $db = $this->database->connection();
        $operator = self::projectContext($actor);
        $paths = $operator['paths'];
        ksort($paths, SORT_STRING);
        $previous = $db->scalar("SELECT pg_catalog.current_setting('flexcrm.org_scope_ltree', true)", [], false) ?? '';
        if ($previous !== '' && (count($paths) !== 1 || reset($paths) !== $previous)) {
            throw FlexCrmAccessContext::inactive();
        }
        $acl = fn (array $ids): array => $this->access->acl('projects.project', $ids);
        if ($paths === [] || $previous !== '') {
            return $this->projects->project($operator, $users, $acl);
        }

        $versions = $lost = [];
        $aborted = false;
        try {
            foreach ($paths as $department => $path) {
                $db->scalar("SELECT pg_catalog.set_config('flexcrm.org_scope_ltree', ?, true)", [$path], false);
                $operator['paths'] = [$department => $path];
                $visible = $this->projects->project($operator, $users, $acl);
                foreach ($visible['versions'] as $id => $revision) {
                    if (isset($versions[$id]) && $versions[$id] !== $revision) {
                        throw FlexCrmAccessContext::inactive();
                    }
                    $versions[$id] = $revision;
                }
                $lost += array_fill_keys($visible['lost'], true);
            }
        } catch (PDOException $error) {
            // PostgreSQL rejects commands after a statement failure. Root rollback clears SET LOCAL.
            $aborted = true;
            throw $error;
        } finally {
            if (!$aborted) {
                $db->scalar("SELECT pg_catalog.set_config('flexcrm.org_scope_ltree', ?, true)", [$previous], false);
            }
        }
        ksort($versions, SORT_STRING);
        ksort($lost, SORT_STRING);

        return ['lost' => array_keys($lost), 'versions' => $versions];
    }

    private static function projectContext(DepartmentImpactEvidence $role): array
    {
        return [
            'actor' => $role->context->actorId, 'paths' => $role->projectPaths(),
            'allows' => static fn (array $facts, array $acl): bool => $role->allows('projects.project.view', $facts, $acl),
        ];
    }
}
