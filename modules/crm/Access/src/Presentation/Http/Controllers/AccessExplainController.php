<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Presentation\Http\Controllers;

use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Application\AccessBatchEvaluator;
use FlexCrm\Modules\Access\Application\AccessExplainService;
use FlexCrm\Modules\Access\Domain\PermissionKeyValidator;
use FlexCrm\Modules\Access\Presentation\Http\Requests\AccessHttp;
use FlexCrm\Modules\Access\Presentation\Http\Requests\AccessInput;
use FlexCrm\Modules\Access\Presentation\Http\Resources\AccessResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class AccessExplainController
{
    public function __construct(
        private AccessExplainService $access,
        private AccessBatchEvaluator $batch,
        private AccessHttp $http,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->query->all();
        AccessInput::keys($input, ['capability'], ['field', 'resource_type', 'resource_id']);
        if (!PermissionKeyValidator::isValid($input['capability'])) {
            throw AccessControlProblems::fromCode('validation_failed', 422);
        }
        $field = isset($input['field']) ? AccessInput::field($input['field']) : null;

        $proof = AccessHttp::proof($request);
        if (isset($input['resource_type']) || isset($input['resource_id'])) {
            unset($input['field']);
            $check = AccessInput::check($input) + ['field' => $field];
            $decision = $this->batch->evaluate(
                $this->http->decisionContext($proof),
                ...AccessHttp::principal($request, $proof),
                checks: ['single' => $check],
            );

            return AccessResource::json(AccessExplainService::trace($decision['results']['single']['deny_reason']));
        }

        return AccessResource::json($this->access->explain($proof->accountId(), $proof->policyEpoch(), $input['capability'], $field));
    }

    public function effective(Request $request): JsonResponse
    {
        $proof = AccessHttp::proof($request);

        return AccessResource::json($this->access->effective(
            $proof->effectivePermissions(),
            $proof->companyId(),
            $proof->roleId(),
            $proof->roleRevision(),
            $proof->policyEpoch(),
        ));
    }
}
