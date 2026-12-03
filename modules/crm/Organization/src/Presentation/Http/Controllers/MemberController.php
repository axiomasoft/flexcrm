<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Application\MemberRemovalService;
use FlexCrm\Modules\Organization\Application\Quotas\SeatReconciliationService;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgCommand;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgLocalPolicy;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRead;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class MemberController
{
    public function __construct(
        private OrgHttpContext $context,
        private OrgRead $read,
        private OrgCommand $commands,
        private ControlPlaneClaims $claims,
        private MemberRemovalService $members,
        private OrgLocalPolicy $policy,
        private SeatReconciliationService $seats,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return new JsonResponse($this->read->page($request, $this->context->actor($request, 'org.member.view'), 'users'));
    }

    public function destroy(Request $request, string $userId): Response
    {
        $actor = $this->context->actor($request, 'wsp.member.remove');
        OrgRequest::input($request, []);
        $identity = OrgRequest::id($userId);
        $claims = $this->claims->capture($request);

        return $this->commands->local($request, $actor, function (string $operation) use ($actor, $identity, $claims): array {
            $this->members->remove($actor, $identity, $claims, $operation);

            return ['status' => 204];
        });
    }

    public function reconcile(Request $request): Response
    {
        $actor = $this->context->actor($request, 'wsp.member.remove');
        $input = OrgRequest::input($request, [
            'freeze_user_id' => ['required_with:activate_user_id', OrgRequest::UUID],
            'activate_user_id' => ['required_with:freeze_user_id', OrgRequest::UUID, 'different:freeze_user_id'],
        ]);

        try {
            return $this->commands->local($request, $actor, function () use ($actor, $input): array {
                if ($input === []) {
                    $result = $this->members->reconcile($actor, $this->policy->limit($actor->accountId, 'org.seats.max'));
                } else {
                    $changed = $this->seats->exchange($actor->accountId, $input['freeze_user_id'], $input['activate_user_id']);
                    $result = ['frozen' => $changed, 'unfrozen' => $changed];
                }

                return ['status' => 200, 'body' => $result];
            });
        } catch (WireError $error) {
            throw OrganizationProblems::fromCode($error->errorCode, $error->httpStatus(), $error->isRetryable());
        }
    }
}
