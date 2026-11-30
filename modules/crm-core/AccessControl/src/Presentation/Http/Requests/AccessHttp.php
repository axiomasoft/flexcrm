<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Requests;

use Closure;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgHttpBoundary;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRequest;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Exceptions\Context\ContextDenied;

final readonly class AccessHttp
{
    public function __construct(
        private OrgTransactionPort $transactions,
        private WireProtocol $wire,
        private UuidGeneratorPort $ids,
        private OrgHttpBoundary $boundary,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $this->boundary->handle($request, static function (Request $request) use ($next): Response {
            try {
                return $next($request);
            } catch (ContextDenied) {
                return (new OrgProblem('tenant_scope_mismatch', 403))->render($request);
            }
        });
    }

    public static function proof(Request $request): OrgAccessProof
    {
        $proof = $request->attributes->get(OrgAccessProof::class);
        if (!$proof instanceof OrgAccessProof) {
            throw new OrgProblem('unauthenticated', 401);
        }

        return $proof;
    }

    public static function sessionKey(OrgAccessProof $proof): string
    {
        if ($proof->principalType !== 'spa' || $proof->actorId !== $proof->principalId
            || !is_string($proof->sessionKey) || preg_match('/\A[a-f0-9]{64}\z/', $proof->sessionKey) !== 1) {
            throw new WireError('interactive_session_required', 403, 'An admitted interactive session is required.');
        }

        return $proof->sessionKey;
    }

    public static function traceparent(Request $request): ?string
    {
        $value = $request->header('traceparent');

        return is_string($value) && preg_match('/\A00-(?!0{32})[0-9a-f]{32}-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}\z/', $value) === 1 ? $value : null;
    }

    public static function selectionHeader(Request $request, string $name, string $alias): ?string
    {
        $values = [...$request->headers->all($name), ...$request->headers->all($alias)];
        if ($values === []) {
            return null;
        }
        if (count($request->headers->all($name)) > 1 || count($request->headers->all($alias)) > 1
            || count(array_unique($values)) > 1 || preg_match(WireContext::UUID_V7, $values[0]) !== 1) {
            throw new WireError('active_role_mismatch', 409, 'Role selection headers are inconsistent.');
        }

        return $values[0];
    }

    public function decisionContext(OrgAccessProof $proof): WireContext
    {
        return $this->transactions->run(function () use ($proof): WireContext {
            $scope = $this->transactions->scope();
            if ($scope->binding === null || $scope->accountId !== $proof->accountId || $scope->scopeId !== $proof->companyId
                || $scope->actorId !== $proof->actorId || $scope->activeRoleId !== $proof->roleId || $scope->scopeMode->isSystem()) {
                throw new WireError('tenant_scope_mismatch', 403, 'The decision does not match the bound tenant.');
            }

            return WireContext::fromClaims([
                'account_id' => $proof->accountId, 'incarnation' => $scope->incarnation, 'company_id' => $proof->companyId,
                'company_mode' => $scope->scopeMode->value, 'actor_id' => $proof->actorId, 'active_role_id' => $proof->roleId,
                'active_role_slug' => $scope->activeRoleSlug, 'role_revision' => $proof->roleRevision,
                'policy_epoch' => $proof->policyEpoch, 'access_epoch' => $proof->accessEpoch, 'org_epoch' => $proof->orgEpoch,
                'issuer_cell' => 'crm-core', 'audience_cell' => 'crm-core', 'issued_at_unix_ms' => 0,
                'nonce' => str_repeat('0', 32), 'hop_count' => 0,
            ], $this->wire->headers);
        });
    }

    /** @return array{string, string, string, int, string, list<string>} */
    public static function principal(Request $request, OrgAccessProof $proof): array
    {
        if ($proof->sessionEpoch < 1 || !is_string($proof->sessionKey) || preg_match('/\A[a-f0-9]{64}\z/', $proof->sessionKey) !== 1
            || ($proof->principalType !== 'api_key' && $proof->principalId !== $proof->actorId)
            || $request->attributes->has(\FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\FlexCrmAccessContext::class.'.delegation')) {
            throw new WireError('role_inactive', 403, 'The active role session is unavailable.');
        }
        $channel = match ($proof->principalType) {
            'spa' => 'web_session', 'api_key' => 'api_key', 'assertion' => 'oauth_token',
        };
        $permissions = array_values(array_filter($proof->effectivePermissions, $proof->allows(...)));

        return [$proof->principalType === 'api_key' ? 'api_key' : 'user', $proof->principalId, $proof->sessionKey,
            $proof->sessionEpoch, $channel, $permissions];
    }

    public function command(Request $request, PreparedAuthorization $auth): WireCall
    {
        $proof = self::proof($request);
        [$context, $incarnation] = $this->transactions->run(function () use ($auth): array {
            $scope = $this->transactions->scope();
            if ($scope->binding === null || $scope->accountId !== $auth->accountId || $scope->scopeId !== $auth->companyId
                || $scope->actorId !== $auth->actorId || $scope->activeRoleId !== $auth->activeRoleId) {
                throw new WireError('tenant_scope_mismatch', 403, 'The command does not match the bound tenant.');
            }

            return [$scope->scopeMode->value, $scope->incarnation];
        });
        $claims = WireContext::fromClaims([
            'account_id' => $auth->accountId, 'incarnation' => $incarnation, 'company_id' => $auth->companyId,
            'company_mode' => $context, 'actor_id' => $auth->actorId, 'active_role_id' => $auth->activeRoleId,
            'active_role_slug' => $auth->activeRoleSlug, 'role_revision' => $auth->roleRevision,
            'policy_epoch' => $auth->policyEpoch, 'access_epoch' => $auth->accessEpoch, 'org_epoch' => $auth->hierarchyEpoch,
            'issuer_cell' => 'crm-core', 'audience_cell' => 'crm-core', 'issued_at_unix_ms' => 0,
            'nonce' => str_repeat('0', 32), 'hop_count' => 0,
        ], $this->wire->headers);
        $body = OrgRequest::body($request);
        $parsed = json_decode($body, flags: JSON_THROW_ON_ERROR);
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode([
            'path' => $request->getPathInfo(), 'query' => (object) $request->query->all(), 'body' => $parsed,
        ], JSON_THROW_ON_ERROR), zeroFloat: true);
        $key = hash('sha256', implode(':', [$proof->principalType, $proof->principalId, $auth->companyId, OrgRequest::key($request)]));

        return new WireCall(new WireOperation((string) $request->route()->getName(), $request->method(), '/internal/v1/access/rest-command'),
            $this->ids->nextUuidV7(), $key, $claims, JcsDigest::ofCanonical($canonical), 2000,
            WireDeadlineBudget::start(2000), self::traceparent($request) ?? '', '', $body);
    }
}
