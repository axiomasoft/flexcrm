<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Controllers;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Application\ActiveRoleSwitchService;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessHttp;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessInput;
use FlexCrm\Modules\AccessControl\Presentation\Http\Resources\AccessResource;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class SwitchRoleController
{
    public function __construct(private ActiveRoleSwitchService $sessions) {}

    public function __invoke(Request $request): JsonResponse
    {
        $proof = AccessHttp::proof($request);
        if ($proof->principalType === 'api_key') {
            throw new WireError('role_switch_forbidden_for_api_key', 403, 'API keys have a pinned role.');
        }
        $session = AccessHttp::sessionKey($proof);
        $input = AccessInput::mutation($request, 'switch');
        $companyHeader = AccessHttp::selectionHeader($request, 'X-FlexCrm-Company-Id', 'X-Company-Id');
        if ($companyHeader !== null && $companyHeader !== $proof->companyId) {
            throw new WireError('active_role_mismatch', 409, 'The tab needs the authoritative company.');
        }
        if ($input['company_id'] !== $proof->companyId) {
            throw new WireError('tenant_scope_mismatch', 403, 'The target company must be admitted before switching.');
        }

        $result = $this->sessions->switch(
            $proof->accountId, $input['company_id'], $proof->actorId, $session, $input['role_id'], 'explicit:'.OrgRequest::key($request),
            AccessHttp::traceparent($request), expectedRole: AccessHttp::selectionHeader($request, 'X-FlexCrm-Active-Role', 'X-Active-Role-Id'),
        );

        return AccessResource::json(array_intersect_key($result, array_flip(AccessResource::SWITCH_RESULT_FIELDS)));
    }
}
