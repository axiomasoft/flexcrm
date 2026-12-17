<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Presentation\Http\Controllers;

use AzGuard\Exceptions\Changes\UnknownPermissionException;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Application\AccessBatchEvaluator;
use FlexCrm\Modules\Access\Application\Actions\ExplainObjectAccessAction;
use FlexCrm\Modules\Access\Application\Dtos\ExplainObjectAccessInput;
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
        private ExplainObjectAccessAction $explainObject,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->query->all();
        if (isset($input['subject_id']) || isset($input['role_id'])) {
            return $this->http->handle($request, function () use ($request, $input): JsonResponse {
                $proof = AccessHttp::proof($request);

                return AccessResource::json($this->explainObject->execute(
                    ExplainObjectAccessInput::fromQuery($input, $proof->actorId(), $proof->roleId()),
                    $this->http->decisionContext($proof),
                    AccessHttp::principal($request, $proof),
                ));
            })->header('Cache-Control', 'no-store');
        }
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

        $context = [$proof->companyId(), $proof->roleId(), $proof->roleRevision(), $proof->policyEpoch()];
        $result = $this->access->effective([], ...$context);
        $permissions = [];
        foreach (array_unique($proof->effectivePermissions()) as $candidate) {
            try {
                $permissions += (array) $this->access->effective([$candidate], ...$context)['permissions'];
            } catch (UnknownPermissionException) {
                // Older tenant matrices can still name a permission absent from the live catalog.
                continue;
            }
        }
        ksort($permissions, SORT_STRING);
        $result['permissions'] = (object) $permissions;

        return AccessResource::json($result);
    }
}
