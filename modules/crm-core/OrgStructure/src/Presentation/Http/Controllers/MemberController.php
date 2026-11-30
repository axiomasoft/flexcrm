<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Controllers;

use FlexCrm\Modules\OrgStructure\Application\MemberRemovalService;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgCommand;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgLocalPolicy;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRead;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRequest;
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
        OrgRequest::input($request, []);

        return $this->commands->local($request, $actor, fn (): array => ['status' => 200, 'body' =>
            $this->members->reconcile($actor, $this->policy->limit($actor->accountId, 'org.seats.max'))]);
    }
}
