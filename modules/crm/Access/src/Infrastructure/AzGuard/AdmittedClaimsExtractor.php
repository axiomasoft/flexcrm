<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use App\Tenancy\OrgScopeExtensionDecoder;
use App\Tenancy\OrgScopeFacility;
use FlexChassis\Runtime\Tenancy\ActiveScopeFrame;
use FlexChassis\Runtime\Tenancy\TenantRefBridge;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Infrastructure\Wire\CrmWireRoleProof;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;

final readonly class AdmittedClaimsExtractor
{
    public function __construct(private Container $app) {}

    /** @return array<string, mixed> */
    public function extract(string $delegationAttribute): array
    {
        $frame = $this->app->bound(OrgScopeFacility::ACTIVE) ? $this->app->make(OrgScopeFacility::ACTIVE) : null;
        $request = $this->app->make('request');
        $proof = $request instanceof Request ? $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE) : null;
        if (!$frame instanceof ActiveScopeFrame || !$proof instanceof AccessProof) {
            throw new WireError('unauthenticated', 401, 'An admitted authorization identity is required.');
        }
        $scope = OrgScopeExtensionDecoder::requiredScope($frame->isolation);
        $sessionKey = $proof->sessionKey();
        if ($proof->accountId() !== $frame->isolation->identity->id || $proof->companyId() !== $scope['companyId']
            || $proof->actorId() !== $scope['actorId'] || $proof->roleId() !== $scope['activeRoleId']
            || (string) $proof->orgEpoch() !== $scope['orgEpoch'] || $sessionKey === null
            || preg_match('/\A[a-f0-9]{64}\z/', $sessionKey) !== 1 || !TenantRefBridge::isUuidV7($proof->principalId())
            || min($proof->accessEpoch(), $proof->policyEpoch(), $proof->orgEpoch(), $proof->roleRevision(), $proof->sessionEpoch()) < 1
            || ($proof->principalType() !== 'api_key' && $proof->principalId() !== $proof->actorId())) {
            throw FlexCrmAccessContext::inactive();
        }
        // Delegation is attached by the authenticated host boundary as server-side request attributes.
        $delegation = $request->attributes->get($delegationAttribute);
        $tools = $delegation['tool_allowlist'] ?? [];
        $agentPermissions = $delegation['permissions'] ?? [];
        $agent = $delegation['agent_id'] ?? null;
        $toolId = $delegation['tool_id'] ?? null;
        if ($delegation !== null && (!is_array($delegation) || !is_string($agent)
            || !TenantRefBridge::isUuidV7($agent) || !is_string($toolId) || $toolId === ''
            || !is_array($tools) || !array_is_list($tools) || !is_array($agentPermissions) || !array_is_list($agentPermissions)
            || array_filter($tools, 'is_string') !== $tools || array_filter($agentPermissions, 'is_string') !== $agentPermissions)) {
            throw FlexCrmAccessContext::inactive();
        }
        $tools = array_values(array_unique($tools));
        sort($tools, SORT_STRING); // Permission identifiers are ASCII.

        return [
            'frame' => $frame,
            'account_id' => $proof->accountId(),
            'company_id' => $proof->companyId(),
            'actor_id' => $proof->actorId(),
            'active_role_id' => $proof->roleId(),
            'active_role_slug' => $scope['activeRoleSlug'],
            'company_mode' => $scope['companyMode'],
            'principal_id' => $proof->principalId(),
            'principal_type' => $proof->principalType() === 'api_key' ? 'api_key' : 'user',
            'channel' => $proof instanceof CrmWireRoleProof ? $proof->channel() : match ($proof->principalType()) {
                'api_key' => 'api_key',
                'spa' => 'web_session',
                'assertion' => $agent === null ? 'oauth_token' : 'mcp_session',
            },
            'session_key' => $sessionKey,
            'session_epoch' => $proof->sessionEpoch(),
            'role_revision' => $proof->roleRevision(),
            'access_epoch' => $proof->accessEpoch(),
            'policy_epoch' => $proof->policyEpoch(),
            'hierarchy_epoch' => $proof->orgEpoch(),
            'proof' => $proof,
            'agent_id' => $agent,
            'tool_allowlist' => $tools,
            'agent_permissions' => $agentPermissions,
            'tool_id' => $toolId,
            'tool_allowlist_hash' => $agent === null ? null : ActiveRoleCacheKeySaltProvider::digest($tools),
        ];
    }
}
