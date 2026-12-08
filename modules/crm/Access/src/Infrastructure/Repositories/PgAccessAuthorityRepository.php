<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Access\Application\Ports\AccessAuthorityQuery;
use FlexCrm\Modules\Access\Application\Ports\RoleRepository;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\PreResolvedOrgScopeCompiler;
use Illuminate\Database\Connection;

final readonly class PgAccessAuthorityRepository implements AccessAuthorityQuery
{
    public function __construct(
        private ScopedDatabasePort $database,
        private RoleRepository $roles,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    public function assertBoundConnection(AccessEvaluationContext $context, int $timeoutMs): object
    {
        $scope = $this->database->scope();
        if ($scope->binding === null || $scope->scopeMode->isSystem() || $scope->accountId !== $context->accountId
            || $scope->incarnation !== $context->incarnation || $scope->scopeId !== $context->companyId
            || $scope->actorId !== $context->actorId || $scope->activeRoleId !== $context->activeRoleId
            || $scope->activeRoleSlug !== $context->activeRoleSlug || $scope->scopeMode !== $context->companyMode
            || min($context->roleRevision, $context->accessEpoch, $context->orgEpoch) < 1) {
            throw AccessControlProblems::fromCode('tenant_scope_mismatch', 403);
        }
        $db = $this->database->connection();
        if ($context->hasDeadline()) {
            $db->scalar(
                "SELECT pg_catalog.set_config('statement_timeout', ?, true)",
                [(string) $context->statementTimeoutMs($timeoutMs)],
                false,
            );
        }

        return $db;
    }

    public function fetchPolicySnapshot(object $db, string $accountId): object
    {
        assert($db instanceof Connection);

        return $db->table('org.org_entitlement_cache')
            ->where('id', 1)
            ->where('account_id', $accountId)
            ->first(['payload_jcs', 'key_id', 'ed25519_sig'])
            ?? throw AccessControlProblems::fromCode('acl_authority_unavailable', 503, retryable: true);
    }

    public function fetchActiveRoleState(object $db, AccessEvaluationContext $context, ?array $session = null): ?object
    {
        assert($db instanceof Connection);
        [$sql, $bindings] = self::activeRoleQuery($context, $session);
        $rows = $db->select(
            "SELECT DISTINCT active_role_id, department_id, seat_state FROM ({$sql} FOR SHARE OF s, a, f NOWAIT) AS sessions LIMIT 2",
            $bindings,
            false,
        );

        return count($rows) === 1 ? $rows[0] : null;
    }

    /** Return a live session for a verified signed actor and the same role/epoch facts as Wire access evaluation. */
    public function wireRoleSession(Connection $db, AccessEvaluationContext $context): ?object
    {
        [$sql, $bindings] = self::activeRoleQuery($context, null);
        $candidates = $db->select(
            "SELECT DISTINCT ON (department_id) session_key, session_epoch, channel, department_id
                FROM ({$sql} AND s.channel IN ('web_session', 'oauth_token', 'mcp_session', 'queue_job')
                      FOR SHARE OF s, a, f NOWAIT) AS sessions
                ORDER BY department_id, session_id LIMIT 2",
            $bindings,
            false,
        );
        return count($candidates) === 1 ? $candidates[0] : null;
    }

    private static function activeRoleQuery(AccessEvaluationContext $context, ?array $session): array
    {
        // Wire identifies a user actor. Only HTTP admission can identify an API key or a specific session.
        [$type, $principalId] = $session ?? ['user', $context->actorId];
        $sql = <<<'SQL'
            SELECT s.active_role_id, a.department_id, u.seat_state,
                   s.id AS session_id, s.session_key, s.session_epoch, s.channel
            FROM access.acc_active_role_sessions s
            JOIN access.acc_user_role_assignments a ON a.id = s.assignment_id
            JOIN access.acc_roles r ON r.id = s.active_role_id
            JOIN access.acc_epoch_fence f ON f.principal_type = s.principal_type
                AND f.principal_id = s.principal_id AND f.company_id = s.company_id
            JOIN org.org_users u ON u.id = ? AND u.status = 'active'
                AND u.deleted_at IS NULL AND u.seat_state <> 'deactivated'
            JOIN org.org_company_members m ON m.user_id = u.id AND m.company_id = s.company_id AND m.deleted_at IS NULL
            JOIN org.org_tree_meta h ON h.id = 1 AND h.hierarchy_epoch = ?
            WHERE s.company_id = ? AND s.active_role_id = ? AND r.code = ? AND r.role_revision = ?
                AND s.principal_type = ? AND s.principal_id = ? AND f.access_epoch = ?
                AND NOT r.is_archived AND r.deleted_at IS NULL AND r.azguard_panel = 'crm'
                AND (r.company_id IS NULL OR r.company_id = s.company_id)
                AND s.invalidated_at IS NULL AND a.revoked_at IS NULL
                AND (s.expires_at IS NULL OR s.expires_at > pg_catalog.statement_timestamp())
                AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.statement_timestamp())
            SQL;
        $bindings = [
            $context->actorId, $context->orgEpoch, $context->companyId, $context->activeRoleId,
            $context->activeRoleSlug, $context->roleRevision, $type, $principalId, $context->accessEpoch,
        ];
        if ($session !== null) {
            $sql .= ' AND s.session_key = ? AND s.session_epoch = ? AND s.channel = ?';
            $bindings = [...$bindings, ...array_slice($session, 2)];
        }

        return [$sql, $bindings];
    }

    public function fetchRoleMatrix(object $db, string $roleId): array
    {
        return $this->roles->matrix($db, $roleId);
    }

    public function resolveDepartmentPlans(object $db, AccessEvaluationContext $context, ?string $pin, array $grants): array
    {
        assert($db instanceof Connection);

        return PreResolvedOrgScopeCompiler::resolve($db, $context->toClaims(), $pin, $grants);
    }

    public function resolveHoldingSubtreeCompanies(object $db, string $actorId, string $companyId): array
    {
        assert($db instanceof Connection);
        $raw = (string) $db->scalar(
            "SELECT org.resolve_visible_companies(?, ?, 'holding_subtree')::text",
            [$actorId, $companyId],
            false,
        );
        $trimmed = trim($raw, '{}');

        return $trimmed === '' ? [] : explode(',', $trimmed);
    }

    public function fetchDepartmentAncestors(object $db, string $companyId, array $departmentIds): array
    {
        assert($db instanceof Connection);
        if ($departmentIds === []) {
            return [];
        }

        return $db->table('org.org_dept_closure')
            ->where('company_id', $companyId)
            ->whereIn('descendant_id', $departmentIds)
            ->get(['descendant_id', 'ancestor_id'])
            ->groupBy('descendant_id')
            ->map(static fn ($group): array => $group->pluck('ancestor_id')->all())
            ->all();
    }

    public function tryAcquireEntityAclLock(object $db, string $companyId, string $type, string $id): bool
    {
        assert($db instanceof Connection);

        return (bool) $db->scalar(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['access:entity-acl:'.$companyId.':'.$type.':'.$id],
            false,
        );
    }

    public function currentTransactionEpoch(object $db): int
    {
        assert($db instanceof Connection);

        return (int) $db->scalar('SELECT pg_catalog.pg_current_xact_id()::text', [], false);
    }

    public function canonicalPolicyHash(array $policy): string
    {
        return hash('sha256', $this->jcs->canonicalize(json_encode((object) $policy, JSON_THROW_ON_ERROR), zeroFloat: true));
    }
}
