<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard;

use App\Tenancy\OrgScopeExtensionDecoder;
use App\Tenancy\OrgScopeFacility;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Kernel\Identity\SubjectRef;
use Closure;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Runtime\Tenancy\TenantRefBridge;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;

final class FlexCrmAccessContext
{
    private ?array $claims = null;
    private ?array $snapshot = null;
    private ?EntitlementDecision $entitlementSnapshot = null;
    private ?string $licensedPermission = null;
    private ?string $licensedFeature = null;
    private bool $featureEnabled = false;

    public function __construct(private readonly Container $app) {}

    /** @param Closure(): mixed $work */
    public function within(Closure $work): mixed
    {
        if ($this->claims !== null) {
            throw new \LogicException('The authorization frame is already active.');
        }
        $this->claims = $this->admittedClaims();
        try {
            return $work();
        } finally {
            $this->claims = $this->snapshot = null;
            $this->entitlementSnapshot = null;
            $this->licensedPermission = $this->licensedFeature = null;
            $this->featureEnabled = false;
        }
    }

    public function claims(): array
    {
        return $this->claims ?? throw self::inactive();
    }

    public function snapshot(): array
    {
        return $this->snapshot ?? throw self::inactive();
    }

    public function assertAdmittedPermission(string $permission, ?array $resource): void
    {
        $claims = $this->claims();
        if (!$claims['proof']->allows($permission) || ($resource['resource_acl_allowed'] ?? true) !== true
            || ($claims['agent_id'] !== null && (!in_array($permission, $claims['agent_permissions'], true)
                || !in_array($claims['tool_id'], $claims['tool_allowlist'], true) || ($resource['agent_acl_allowed'] ?? false) !== true))) {
            throw new WireError('authorization_denied', 403, 'The requested operation is unavailable.');
        }
    }

    public function verifyEntitlement(string $permission, ?string $feature, bool $write): void
    {
        $claims = $this->claims();
        $features = $claims['agent_id'] === null ? [$feature] : ['ai.mcp.enabled', $feature];
        $features = array_unique(array_filter($features, 'is_string'));
        $this->licensedPermission = $permission;
        $this->licensedFeature = $features[array_key_first($features)] ?? null;
        try {
            foreach ($features as $required) {
                $decision = $this->app->make(TariffGatePort::class)->requireFeature(
                    $claims['account_id'], $required, $write, $claims['policy_epoch'],
                );
                if ($this->entitlementSnapshot !== null && $this->entitlementSnapshot->policyEpoch !== $decision->policyEpoch) {
                    throw new WireError('authorization_stale_revoked', 403, 'The entitlement policy changed during authorization.');
                }
                $this->entitlementSnapshot = new EntitlementDecision($decision->policyEpoch,
                    $decision->stale || ($this->entitlementSnapshot?->stale ?? false));
            }
            $this->featureEnabled = true;
        } catch (WireError $error) {
            if ($error->errorCode !== 'tariff_feature_disabled') {
                throw $error;
            }
        }
    }

    public function admitPreparedMutation(PreparedAuthorization $authorization): void
    {
        $claims = $this->claims();
        if (!$authorization->mutation || $authorization->staleEntitlements
            || !$claims['proof']->allows($authorization->permission)
            || $authorization->accountId !== $claims['account_id'] || $authorization->companyId !== $claims['company_id']
            || $authorization->actorId !== $claims['actor_id'] || $authorization->activeRoleId !== $claims['active_role_id']
            || $authorization->principalId !== $claims['principal_id'] || $authorization->principalType !== $claims['principal_type']
            || $authorization->policyEpoch < $claims['policy_epoch']) {
            throw new WireError('authorization_stale_revoked', 403, 'The prepared authorization is no longer current.');
        }
        $this->licensedPermission = $authorization->permission;
        $this->featureEnabled = true;
        $this->entitlementSnapshot = new EntitlementDecision($authorization->policyEpoch, false);
    }

    public function verifiedPermission(string $permission): bool
    {
        return $this->licensedPermission === $permission;
    }

    public function tariffApplies(string $permission): bool
    {
        return $permission === $this->licensedPermission && $this->licensedFeature !== null;
    }

    public function featureEnabled(string $permission): bool
    {
        return $this->featureEnabled && $permission === $this->licensedPermission;
    }

    public function entitlementSnapshot(): ?EntitlementDecision
    {
        return $this->entitlementSnapshot;
    }

    public function matches(EvaluationContext $evaluation, SubjectRef $subject): bool
    {
        $claims = $this->claims();

        return $evaluation->panel()->id() === 'crm'
            && $evaluation->scope()->tenant->type() === 'account'
            && $evaluation->scope()->tenant->id() === $claims['account_id']
            && $subject->type() === $claims['principal_type'] && $subject->id() === $claims['principal_id'];
    }

    /** Called only by the transaction initializer on AzGuard's admitted backend. */
    public function capture(ConnectionInterface $db): void
    {
        $claims = $this->claims();
        $session = $db->selectOne(<<<'SQL'
            SELECT s.id AS session_id, s.session_epoch, a.id AS assignment_id, a.department_id,
                   r.role_revision, f.access_epoch, f.org_scope_epoch, h.hierarchy_epoch, u.seat_state,
                   LEAST(a.expires_at, s.expires_at) AS expires_at,
                   (SELECT policy_epoch FROM org.org_entitlement_cache WHERE account_id = ?) AS cached_policy_epoch,
                   pg_catalog.current_setting('flexcrm.visible_company_ids') AS visible_companies,
                   CASE WHEN pg_catalog.current_setting('flexcrm.company_mode') = 'holding_all'
                        THEN org.resolve_visible_companies(u.id, s.company_id, 'holding_subtree')::text
                        ELSE pg_catalog.current_setting('flexcrm.visible_company_ids') END AS subtree_companies
            FROM access.acc_active_role_sessions s
            JOIN access.acc_user_role_assignments a ON a.id = s.assignment_id
            JOIN access.acc_roles r ON r.id = s.active_role_id
            JOIN org.org_users u ON u.id = ? AND u.status = 'active' AND u.deleted_at IS NULL AND u.seat_state <> 'deactivated'
            JOIN access.acc_epoch_fence f ON (f.principal_type, f.principal_id, f.company_id)
                 = (s.principal_type, s.principal_id, s.company_id)
            CROSS JOIN org.org_tree_meta h
            WHERE s.session_key = ? AND s.channel = ? AND s.principal_type = ? AND s.principal_id = ? AND s.company_id = ?
              AND s.active_role_id = ? AND r.code = ? AND r.azguard_panel = 'crm' AND h.id = 1
              AND (r.company_id IS NULL OR r.company_id = s.company_id)
              AND s.invalidated_at IS NULL AND a.revoked_at IS NULL AND r.deleted_at IS NULL AND NOT r.is_archived
              AND (s.expires_at IS NULL OR s.expires_at > pg_catalog.statement_timestamp())
              AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.statement_timestamp())
            SQL, [
                $claims['account_id'], $claims['actor_id'], $claims['session_key'], $claims['channel'], $claims['principal_type'],
                $claims['principal_id'], $claims['company_id'], $claims['active_role_id'], $claims['active_role_slug'],
            ], false);
        $policyEpoch = $this->entitlementSnapshot?->policyEpoch ?? $claims['policy_epoch'];
        if ($session === null || (int) $session->session_epoch !== $claims['session_epoch']
            || (int) $session->role_revision !== $claims['role_revision']
            || (int) $session->access_epoch !== $claims['access_epoch']
            || (int) $session->hierarchy_epoch !== $claims['hierarchy_epoch']
            || ($session->cached_policy_epoch !== null && (int) $session->cached_policy_epoch > $policyEpoch)) {
            throw self::inactive();
        }
        $versions = [
            'session_id' => $session->session_id, 'assignment_id' => $session->assignment_id,
            'role_revision' => (int) $session->role_revision, 'session_epoch' => (int) $session->session_epoch,
            'access_epoch' => (int) $session->access_epoch, 'org_scope_epoch' => (int) $session->org_scope_epoch,
            'hierarchy_epoch' => (int) $session->hierarchy_epoch, 'policy_epoch' => $policyEpoch,
            'expires_at' => $session->expires_at,
            'seat_state' => $session->seat_state,
            'visible_companies' => self::companyIds($session->visible_companies),
            'subtree_companies' => self::companyIds($session->subtree_companies),
        ];
        if ($this->snapshot !== null) {
            if (array_intersect_key($this->snapshot, $versions) !== $versions) {
                throw self::inactive();
            }
            return;
        }
        $permissions = [];
        foreach ($db->select(<<<'SQL'
            SELECT permission_key, effect, data_scope, stage_scope_json, field_policy_json, condition_json
            FROM access.acc_role_permissions WHERE role_id = ? AND (company_id = ? OR company_id IS NULL)
            SQL, [$claims['active_role_id'], $claims['company_id']], false) as $row) {
            $permissions[$row->permission_key] = [
                'role_id' => $claims['active_role_id'], 'effect' => $row->effect, 'data_scope' => $row->data_scope,
                'stage_scope' => self::decodePolicy($row->stage_scope_json),
                'field_policy' => self::decodePolicy($row->field_policy_json),
                'condition' => self::decodePolicy($row->condition_json),
            ];
        }
        $this->snapshot = $versions + [
            'permissions' => $permissions,
            'departments' => PreResolvedOrgScopeCompiler::resolve($db, $claims, $session->department_id, $permissions),
        ];
    }

    private static function companyIds(string $ids): array
    {
        $ids = $ids === '{}' ? [] : explode(',', substr($ids, 1, -1));
        if (array_filter($ids, TenantRefBridge::isUuidV7(...)) !== $ids) {
            throw self::inactive();
        }
        sort($ids, SORT_STRING);

        return $ids;
    }

    private static function decodePolicy(?string $value): array
    {
        return $value === null ? [] : json_decode($value, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    private function admittedClaims(): array
    {
        $frame = $this->app->bound(OrgScopeFacility::ACTIVE) ? $this->app->make(OrgScopeFacility::ACTIVE) : null;
        $request = $this->app->make('request');
        $proof = $request instanceof Request ? $request->attributes->get(OrgAccessProof::class) : null;
        if (!$frame instanceof OrgScopeFacility || !$proof instanceof OrgAccessProof) {
            throw new WireError('unauthenticated', 401, 'An admitted authorization identity is required.');
        }
        $scope = OrgScopeExtensionDecoder::requiredScope($frame->isolation);
        if ($proof->accountId !== $frame->isolation->identity->id || $proof->companyId !== $scope['companyId']
            || $proof->actorId !== $scope['actorId'] || $proof->roleId !== $scope['activeRoleId']
            || (string) $proof->orgEpoch !== $scope['orgEpoch'] || $proof->sessionKey === null
            || preg_match('/\A[a-f0-9]{64}\z/', $proof->sessionKey) !== 1 || !TenantRefBridge::isUuidV7($proof->principalId) || min(
                $proof->accessEpoch, $proof->policyEpoch, $proof->orgEpoch, $proof->roleRevision, $proof->sessionEpoch,
            ) < 1 || ($proof->principalType !== 'api_key' && $proof->principalId !== $proof->actorId)) {
            throw self::inactive();
        }
        // Delegation is attached by the authenticated host boundary as server-side request attributes.
        $delegation = $request->attributes->get(self::class.'.delegation');
        $tools = $delegation['tool_allowlist'] ?? [];
        $agentPermissions = $delegation['permissions'] ?? [];
        $agent = $delegation['agent_id'] ?? null;
        $toolId = $delegation['tool_id'] ?? null;
        if ($delegation !== null && (!is_array($delegation) || !is_string($agent)
            || !TenantRefBridge::isUuidV7($agent) || !is_string($toolId) || $toolId === ''
            || !is_array($tools) || !array_is_list($tools) || !is_array($agentPermissions) || !array_is_list($agentPermissions)
            || array_filter($tools, 'is_string') !== $tools || array_filter($agentPermissions, 'is_string') !== $agentPermissions)) {
            throw self::inactive();
        }
        $tools = array_values(array_unique($tools));
        sort($tools, SORT_STRING); // Permission identifiers are ASCII.

        return [
            'frame' => $frame, 'account_id' => $proof->accountId, 'company_id' => $proof->companyId,
            'actor_id' => $proof->actorId, 'active_role_id' => $proof->roleId, 'active_role_slug' => $scope['activeRoleSlug'],
            'company_mode' => $scope['companyMode'], 'principal_id' => $proof->principalId,
            'principal_type' => $proof->principalType === 'api_key' ? 'api_key' : 'user',
            'channel' => match ($proof->principalType) {
                'api_key' => 'api_key', 'spa' => 'web_session', 'assertion' => $agent === null ? 'oauth_token' : 'mcp_session',
            },
            'session_key' => $proof->sessionKey, 'session_epoch' => $proof->sessionEpoch, 'role_revision' => $proof->roleRevision,
            'access_epoch' => $proof->accessEpoch, 'policy_epoch' => $proof->policyEpoch, 'hierarchy_epoch' => $proof->orgEpoch,
            'proof' => $proof, 'agent_id' => $agent, 'tool_allowlist' => $tools,
            'agent_permissions' => $agentPermissions, 'tool_id' => $toolId,
            'tool_allowlist_hash' => $agent === null ? null : ActiveRoleCacheKeySaltProvider::digest($tools),
        ];
    }

    public static function inactive(): WireError
    {
        return new WireError('role_inactive', 403, 'The selected role session is unavailable.');
    }
}
