<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Middleware;

use Closure;
use FlexCrm\Modules\AccessControl\Application\AccessExplainService;
use FlexCrm\Modules\AccessControl\Application\ActiveRoleSwitchService;
use FlexCrm\Modules\AccessControl\Presentation\Http\AccessProblemRenderer;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessHttp;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\ReboundAccessProof;
use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class EnforceActiveRoleConsistency
{
    public function __construct(private ActiveRoleSwitchService $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $proof = AccessHttp::proof($request);
        if ($proof->principalType() !== 'spa') {
            return $next($request);
        }
        $key = AccessHttp::sessionKey($proof);
        $snapshot = $this->sessions->inspect($proof->accountId(), $proof->companyId(), $proof->actorId(), $key);
        $session = $snapshot['session'];
        if ($snapshot['state']['role_inactive']) {
            $roles = [];
            foreach ($snapshot['roles'] as $role) {
                $roles[$role->id] = ['id' => $role->id, 'code' => $role->code];
            }
            $response = AccessProblemRenderer::render($request, 'role_inactive', 403);
            $response->setData($response->getData(true) + ['switchable_roles' => array_values($roles)]);

            return $response;
        }
        $role = $session?->active_role_id ?? $snapshot['state']['initial_role'];
        $requestedRole = AccessHttp::selectionHeader($request, 'X-FlexCrm-Active-Role', 'X-Active-Role-Id');
        $requestedCompany = AccessHttp::selectionHeader($request, 'X-FlexCrm-Company-Id', 'X-Company-Id');
        if (($requestedRole !== null && $role !== $requestedRole)
            || ($requestedCompany !== null && $requestedCompany !== $proof->companyId())
            || $role !== $proof->roleId()) {
            if ($request->routeIs('access.explain')) {
                $response = AccessProblemRenderer::render($request, 'active_role_mismatch', 409);
                $response->setData($response->getData(true) + AccessExplainService::trace('active_role_mismatch'));

                return $response;
            }
            throw new HttpProblemException('active_role_mismatch', 409);
        }

        if ($session === null) {
            $activation = $this->sessions->switch(
                $proof->accountId(),
                $proof->companyId(),
                $proof->actorId(),
                $key,
                $role,
                'initial:'.$role,
                AccessHttp::traceparent($request),
                initial: true,
            );
            if ($activation['policy_epoch'] !== $proof->policyEpoch()) {
                throw new HttpProblemException('authorization_changed', 409, true);
            }
            $request->attributes->set(
                AccessProofContract::REQUEST_ATTRIBUTE,
                ReboundAccessProof::withActivation($proof, $activation['access_epoch'], $activation['session_epoch'], $activation['role_revision'], $key),
            );
        }

        return $next($request);
    }
}
