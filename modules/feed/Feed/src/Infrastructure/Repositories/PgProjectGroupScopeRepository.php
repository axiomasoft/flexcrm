<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\{ScopeContext, ScopeMode};
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\FeedPanelProvider;
use Illuminate\Database\Connection;

final readonly class PgProjectGroupScopeRepository
{
    public function __construct(private FeedDatabase $database, private TenantSqlGuard $guard) {}

    /** Only values from the verified deployment may be installed by TenantSqlTransaction. */
    public static function bound(ScopeContext $scope): ScopeContext
    {
        if ($scope->scopeMode !== ScopeMode::Scoped || $scope->visibleScopeIds !== [$scope->scopeId]
            || $scope->binding?->resourceRef !== 'account:'.$scope->accountId
            || $scope->binding->recoveryGeneration === null || $scope->extensionGucs !== []) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.project_scope_required', 'Verified company scope required.');
        }

        return new ScopeContext(
            $scope->gucPrefix, $scope->accountId, $scope->incarnation, $scope->scopeId, $scope->scopeMode, $scope->visibleScopeIds,
            $scope->actorId, $scope->activeRoleId, $scope->searchPath, [
                'feed.project_binding_incarnation' => $scope->binding->incarnation,
                'feed.project_binding_generation' => $scope->binding->recoveryGeneration,
            ], $scope->activeRoleSlug, $scope->scopeGucNoun, $scope->scopeDescriptor, $scope->binding,
            statementTimeoutMs: $scope->statementTimeoutMs,
        );
    }

    private function connection(FeedAccess $access): Connection
    {
        $db = $this->database->connection();
        if ($db->transactionLevel() !== 1 || !$this->guard->context($db)->matchesTransactionIdentity($access->scope)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.project_scope_mismatch', 'Invalid transaction scope.');
        }

        return $db;
    }

    public function lockEnsure(FeedAccess $access, string $project): ?string
    {
        $db = $this->connection($access);
        $args = [$access->companyId(), $project];
        $db->selectOne('SELECT feed.lock_project_group_ensure_v1(?, ?)', $args, false);

        return $db->scalar('SELECT group_id FROM feed.project_group_scopes WHERE company_id = ? AND project_id = ?', $args, false);
    }

    public function bind(FeedAccess $access, string $project, string $group, int $epoch): void
    {
        $db = $this->connection($access);
        $binding = $db->selectOne('SELECT group_id, acl_epoch, write_state FROM feed.ensure_project_group_scope_v1(?, ?, ?, ?)',
            [$access->companyId(), $project, $group, $epoch], false);
        if ($binding?->group_id !== $group || $binding->acl_epoch !== $epoch || $binding->write_state !== 'active'
            || $this->membership($access, $group, true)?->project_id !== $project) {
            throw new DomainProblem(ProblemCategory::Conflict, 'feed.project_binding_changed', 'Project binding is no longer current.');
        }
    }

    /** @return array{projectId:string,resourceId:string,appliedEpoch:int,operationId:string} */
    public function applyFence(
        FeedAccess $access, string $project, string $group, int $epoch, string $decision, string $operation, string $digest,
    ): array {
        $row = $this->connection($access)->selectOne(<<<'SQL'
            SELECT project_id, group_id, acl_epoch, last_operation_id
            FROM feed.apply_project_group_fence_v1(?, ?, ?, ?, ?, ?, decode(?, 'hex'))
            SQL, [$access->companyId(), $project, $group, $epoch, $decision === 'archive' ? 'archived' : 'active',
                $operation, $digest], false);

        return ['projectId' => $row->project_id, 'resourceId' => $row->group_id,
            'appliedEpoch' => $row->acl_epoch, 'operationId' => $row->last_operation_id];
    }

    /** Reads and locks the same owner rows, never through an administrator or replica. */
    public function membership(FeedAccess $access, string $group, bool $lock = false): ?object
    {
        $suffix = $lock ? ' FOR SHARE OF g, m NOWAIT' : '';

        return $this->connection($access)->selectOne(<<<'SQL'
            SELECT s.project_id, s.acl_epoch, s.write_state, g.revision, g.membership_generation, m.revision AS member_revision
            FROM feed.sck_groups g
            JOIN feed.sck_group_members m ON m.group_id = g.id AND m.state = 'active' AND m.actor_ref = ?
            LEFT JOIN feed.project_group_scopes s ON s.company_id = ? AND s.group_id = g.id
            WHERE g.id = ? AND g.installation = ? AND g.panel = ? AND g.host_type = 'group'
                AND g.host_key = ? AND g.surface_kind = 'flexcrm.group-feed' AND g.surface_incarnation = 1
            SQL.$suffix, ['user:'.$access->actorId(), $access->companyId(), $group, $access->accountId(), FeedPanelProvider::ID,
                $access->companyId().':'.$group], false);
    }

    public function lockWrite(FeedAccess $access, string $project, string $group, int $epoch): void
    {
        $this->connection($access)->selectOne('SELECT feed.lock_project_group_write_v1(?, ?, ?, ?)',
            [$access->companyId(), $project, $group, $epoch], false);
    }

    /** Enforces the local project fence before poll vote or announcement acknowledgement. */
    public function requireActiveProjectScope(FeedAccess $access, string $group): object
    {
        $row = $this->membership($access, $group, true);
        if ($row === null || $row->project_id === null || $row->write_state !== 'active') {
            throw new DomainProblem(ProblemCategory::Conflict, 'feed.project_group_archived', 'Project group is archived or inaccessible.');
        }
        $this->lockWrite($access, (string) $row->project_id, $group, (int) $row->acl_epoch);

        return $row;
    }
}
