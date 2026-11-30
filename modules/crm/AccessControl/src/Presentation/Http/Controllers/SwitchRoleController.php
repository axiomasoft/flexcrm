<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Controllers;

use FlexCrm\Modules\AccessControl\Application\ActiveRoleSwitchService;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessHttp;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessInput;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessRequestReader;
use FlexCrm\Modules\AccessControl\Presentation\Http\Resources\AccessResource;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class SwitchRoleController
{
    public function __construct(private ActiveRoleSwitchService $sessions) {}

    public function __invoke(Request $request): JsonResponse
    {
        $proof = AccessHttp::proof($request);
        if ($proof->principalType() === 'api_key') {
            throw new HttpProblemException('role_switch_forbidden_for_api_key', 403);
        }
        $session = AccessHttp::sessionKey($proof);
        $input = AccessInput::mutation($request, 'switch');
        $companyHeader = AccessHttp::selectionHeader($request, 'X-FlexCrm-Company-Id', 'X-Company-Id');
        if ($companyHeader !== null && $companyHeader !== $proof->companyId()) {
            throw new HttpProblemException('active_role_mismatch', 409);
        }
        if ($input['company_id'] !== $proof->companyId()) {
            throw new HttpProblemException('tenant_scope_mismatch', 403);
        }

        $result = $this->sessions->switch(
            $proof->accountId(),
            $input['company_id'],
            $proof->actorId(),
            $session,
            $input['role_id'],
            'explicit:'.AccessRequestReader::key($request),
            AccessHttp::traceparent($request),
            expectedRole: AccessHttp::selectionHeader($request, 'X-FlexCrm-Active-Role', 'X-Active-Role-Id'),
        );

        return AccessResource::json(array_intersect_key($result, array_flip(AccessResource::SWITCH_RESULT_FIELDS)));
    }
}
