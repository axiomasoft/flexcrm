<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Middleware;

use Closure;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Application\AccessExplainService;
use FlexCrm\Modules\AccessControl\Application\ActiveRoleSwitchService;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessHttp;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class EnforceActiveRoleConsistency
{
    public function __construct(private ActiveRoleSwitchService $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $proof = AccessHttp::proof($request);
        if ($proof->principalType !== 'spa') {
            return $next($request);
        }
        $key = AccessHttp::sessionKey($proof);
        $snapshot = $this->sessions->inspect($proof->accountId, $proof->companyId, $proof->actorId, $key);
        $session = $snapshot['session'];
        if ($snapshot['state']['role_inactive']) {
            $roles = [];
            foreach ($snapshot['roles'] as $role) {
                $roles[$role->id] = ['id' => $role->id, 'code' => $role->code];
            }
            $response = (new OrgProblem('role_inactive', 403))->render($request);
            $response->setData($response->getData(true) + ['switchable_roles' => array_values($roles)]);

            return $response;
        }
        $role = $session?->active_role_id ?? $snapshot['state']['initial_role'];
        $requestedRole = AccessHttp::selectionHeader($request, 'X-FlexCrm-Active-Role', 'X-Active-Role-Id');
        $requestedCompany = AccessHttp::selectionHeader($request, 'X-FlexCrm-Company-Id', 'X-Company-Id');
        if (($requestedRole !== null && $role !== $requestedRole)
            || ($requestedCompany !== null && $requestedCompany !== $proof->companyId)
            || $role !== $proof->roleId) {
            if ($request->routeIs('access.explain')) {
                $response = (new OrgProblem('active_role_mismatch', 409))->render($request);
                $response->setData($response->getData(true) + AccessExplainService::trace('active_role_mismatch'));

                return $response;
            }
            throw new WireError('active_role_mismatch', 409, 'The tab needs the authoritative active role.');
        }

        if ($session === null) {
            $activation = $this->sessions->switch($proof->accountId, $proof->companyId, $proof->actorId, $key, $role,
                'initial:'.$role, AccessHttp::traceparent($request), initial: true);
            if ($activation['policy_epoch'] !== $proof->policyEpoch) {
                throw new WireError('authorization_changed', 409, 'The session must be admitted against the current policy.', true);
            }
            $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
                $proof->accountId, $proof->companyId, $proof->actorId, $proof->roleId, $proof->principalType, $proof->principalId,
                $activation['access_epoch'], $proof->policyEpoch, $proof->orgEpoch, $proof->effectivePermissions, $proof->tokenAbilities,
                $activation['session_epoch'], $activation['role_revision'], $key, $proof->assignableRoleIds,
            ));
        }

        return $next($request);
    }
}
