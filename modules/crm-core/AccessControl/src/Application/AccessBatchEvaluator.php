<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\AccessControl\Domain\FieldPolicyMode;
use FlexCrm\Modules\OrgStructure\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use Illuminate\Database\Connection;
use stdClass;

final readonly class AccessBatchEvaluator
{
    /** A resource type is bound to its authoritative relation and capability vocabulary. */
    private const array ORG_RESOURCES = [
        'org_company' => ['org.org_companies', 'org.company.view'],
        'org_department' => ['org.org_departments', 'org.department.view'],
        'org_user' => ['org.org_company_members', 'org.member.view'],
    ];

    public function __construct(
        private ScopedDatabasePort $database,
        private RoleAdministrationService $roles,
        private Ed25519SnapshotVerifier $verifier,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * The principal is obtained from verified admission. Wire claims have an actor ID,
     * which can also represent the owner of an API key, so they cannot supply a principal type.
     */
    public function evaluate(
        WireContext $claims, string $principalType, string $principalId,
        string $sessionKey, int $sessionEpoch, string $channel, array $permissions, array $checks,
        ?int $expectedEpoch = null, ?WireDeadlineBudget $deadline = null,
    ): array {
        if ($this->database->isActive()) {
            throw self::unavailable();
        }
        $snapshot = $this->database->run(function () use ($claims, $deadline): object {
            $db = $this->boundConnection($claims, $deadline);

            return $this->policyRow($db, $claims->accountId);
        });
        $policy = $this->verifier->verify($claims->accountId, $snapshot->payload_jcs, $snapshot->ed25519_sig, $snapshot->key_id);
        if ($policy->policy_epoch !== $claims->policyEpoch || strtotime($policy->issued_at) > time()
            || strtotime($policy->read_stale_until) <= time()) {
            throw self::unavailable();
        }

        return $this->database->run(function () use ($claims, $principalType, $principalId, $sessionKey, $sessionEpoch, $channel, $permissions, $checks, $expectedEpoch, $deadline, $policy, $snapshot): array {
            $db = $this->boundConnection($claims, $deadline);
            if (get_object_vars($snapshot) !== get_object_vars($this->policyRow($db, $claims->accountId))) {
                throw self::unavailable();
            }
            $state = $this->activeRole($db, $claims, $principalType, $principalId, $sessionKey, $sessionEpoch, $channel);
            if ($expectedEpoch !== null && $expectedEpoch !== $claims->accessEpoch) {
                $state = null;
            }
            $matrix = $state === null ? [] : $this->roles->matrix($db, $claims->activeRoleId);
            $requested = [];
            $results = [];
            $permissions = array_fill_keys($permissions, true);
            foreach ($checks as $ref => $check) {
                $grant = isset($permissions[$check['capability']]) ? ($matrix[$check['capability']] ?? null) : null;
                $reason = self::denyReason($policy->features, $state !== null, $check, $grant);
                $results[$ref] = [
                    'allowed' => false, 'deny_reason' => $reason, 'effective_scope' => 'none',
                    'fls_policy_hash' => $this->policyHash($grant['field_policy'] ?? []),
                ];
                if ($reason === null) {
                    $requested[$check['resource_type']][$ref] = $check + ['scope' => $grant['data_scope']];
                }
            }
            foreach ($requested as $type => $items) {
                $this->resolveResources($db, $claims, $type, $items, $results);
            }
            if ($deadline !== null && $deadline->remainingMs() === 0) {
                throw self::unavailable();
            }

            return ['results' => $results, 'access_epoch' => $claims->accessEpoch, 'role_revision' => $claims->roleRevision,
                'policy_epoch' => $claims->policyEpoch, 'evaluated_at' => gmdate('Y-m-d\TH:i:s\Z')];
        });
    }

    public static function denyReason(stdClass $features, bool $active, array $check, ?array $grant): ?string
    {
        $feature = AccessExplainService::featureFor($check['capability']);
        if ($feature !== null && ($features->{$feature} ?? false) !== true) {
            return 'tariff_feature_disabled';
        }
        if (!$active) {
            return 'active_role_mismatch';
        }
        if ($grant === null || $grant['effect'] !== 'allow' || $grant['data_scope'] === 'none'
            || $grant['condition'] !== [] || $grant['stage_scope'] !== []) {
            return 'rbac_denied';
        }
        $field = $check['field'] ?? null;
        if ($field !== null) {
            $policy = ResolvedFieldPolicy::resolve(AccessExplainService::paths($field), $grant['field_policy']);
            if ($policy->mode($field)->rank() < FieldPolicyMode::ReadOnly->rank()) {
                return 'fls_denied';
            }
        }

        return null;
    }

    private function resolveResources(Connection $db, WireContext $claims, string $type, array $items, array &$results): void
    {
        [$table, $capability] = self::ORG_RESOURCES[$type] ?? throw self::unavailable();
        $ids = array_values(array_unique(array_column($items, 'resource_id')));
        $key = $type === 'org_user' ? 'user_id' : 'id';
        $companyColumn = $type === 'org_company' ? 'id' : 'company_id';
        $visible = $db->table($table)->whereIn($key, $ids)->where($companyColumn, $claims->companyId)
            ->whereNull('deleted_at')->pluck($key)->flip()->all();
        $aclRows = $db->table('access.acc_resource_acls')->where('company_id', $claims->companyId)
            ->where('resource_type', $type)->whereIn('resource_id', $ids)
            ->whereRaw('(expires_at IS NULL OR expires_at > pg_catalog.statement_timestamp())')
            ->get(['resource_id', 'subject_type', 'subject_id', 'access_level'])->groupBy('resource_id');
        foreach ($items as $ref => $check) {
            $id = $check['resource_id'];
            $acl = $aclRows->get($id, []);
            $matches = false;
            foreach ($acl as $entry) {
                if (($entry->subject_type === 'user' && $entry->subject_id === $claims->actorId
                        || $entry->subject_type === 'role' && $entry->subject_id === $claims->activeRoleId)
                    && in_array($entry->access_level, ['read', 'write', 'owner'], true)) {
                    $matches = true;
                }
            }
            $reason = match (true) {
                $check['capability'] !== $capability => 'rbac_denied',
                $check['scope'] === 'own' && $type === 'org_user' && $id !== $claims->actorId => 'rbac_denied',
                !in_array($check['scope'], ['company', 'holding_subtree', 'holding_all'], true)
                    && !($type === 'org_user' && $check['scope'] === 'own' && $id === $claims->actorId) => 'rbac_denied',
                count($acl) > 0 && !$matches => 'acl_denied',
                !isset($visible[$id]) => 'rls_denied',
                default => null,
            };
            $results[$ref]['allowed'] = $reason === null;
            $results[$ref]['deny_reason'] = $reason;
            $results[$ref]['effective_scope'] = $reason === null ? ($check['scope'] === 'own' ? 'own' : 'company') : 'none';
        }
    }

    private function activeRole(Connection $db, WireContext $claims, string $type, string $principalId,
        string $sessionKey, int $sessionEpoch, string $channel): ?object
    {
        return $db->selectOne(<<<'SQL'
            SELECT s.active_role_id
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
                AND s.session_key = ? AND s.session_epoch = ? AND s.channel = ?
                AND NOT r.is_archived AND r.deleted_at IS NULL AND r.azguard_panel = 'crm'
                AND (r.company_id IS NULL OR r.company_id = s.company_id)
                AND s.invalidated_at IS NULL AND a.revoked_at IS NULL
                AND (s.expires_at IS NULL OR s.expires_at > pg_catalog.statement_timestamp())
                AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.statement_timestamp())
            FOR SHARE OF s, a, f NOWAIT
            SQL, [$claims->actorId, $claims->orgEpoch, $claims->companyId, $claims->activeRoleId, $claims->activeRoleSlug,
                $claims->roleRevision, $type, $principalId, $claims->accessEpoch, $sessionKey, $sessionEpoch, $channel], false);
    }

    private function boundConnection(WireContext $claims, ?WireDeadlineBudget $deadline): Connection
    {
        $scope = $this->database->scope();
        if ($scope->binding === null || $scope->scopeMode->isSystem() || $scope->accountId !== $claims->accountId
            || $scope->incarnation !== $claims->incarnation || $scope->scopeId !== $claims->companyId
            || $scope->actorId !== $claims->actorId || $scope->activeRoleId !== $claims->activeRoleId
            || $scope->activeRoleSlug !== $claims->activeRoleSlug || $scope->scopeMode !== $claims->companyMode) {
            throw new WireError('tenant_scope_mismatch', 403, 'The signed context does not match the bound tenant.');
        }
        $db = $this->database->connection();
        if ($deadline !== null) {
            $db->scalar("SELECT pg_catalog.set_config('statement_timeout', ?, true)", [(string) min(150, $deadline->statementTimeoutMs())], false);
        }

        return $db;
    }

    private function policyRow(Connection $db, string $account): object
    {
        return $db->table('org.org_entitlement_cache')->where('id', 1)->where('account_id', $account)
            ->first(['payload_jcs', 'key_id', 'ed25519_sig']) ?? throw self::unavailable();
    }

    private function policyHash(array $policy): string
    {
        return hash('sha256', $this->jcs->canonicalize(json_encode((object) $policy, JSON_THROW_ON_ERROR), zeroFloat: true));
    }

    public static function unavailable(): WireError
    {
        return new WireError('acl_authority_unavailable', 503, 'The current access authority is unavailable.', true);
    }
}
