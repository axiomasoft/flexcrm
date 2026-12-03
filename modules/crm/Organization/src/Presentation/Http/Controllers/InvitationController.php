<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use FlexCrm\Modules\Organization\Contracts\AccessProofContract;
use FlexCrm\Modules\Organization\Application\InvitationService;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgCommand;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgProblem;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRead;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRequest;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class InvitationController
{
    public function __construct(
        private OrgHttpContext $context,
        private OrgCommand $commands,
        private ControlPlaneClaims $claims,
        private OrgRead $read,
        private InvitationService $invitations,
    ) {}

    public function store(Request $request): Response
    {
        $actor = $this->context->actor($request, 'org.member.invite');
        $input = OrgRequest::input($request, [
            'delivery_email' => 'required|string|email:rfc|max:254', 'target_role_id' => ['required', OrgRequest::UUID],
            'department_id' => ['sometimes', 'nullable', OrgRequest::UUID], 'expires_in_seconds' => 'sometimes|required|integer|between:1,604800',
        ]) + ['expires_in_seconds' => 86400];
        $input['expires_in_seconds'] = (int) $input['expires_in_seconds'];
        $proof = $request->attributes->get(\FlexCrm\Modules\Organization\Contracts\AccessProofContract::REQUEST_ATTRIBUTE);
        if (!in_array($input['target_role_id'], $proof->assignableRoleIds(), true)) {
            throw new OrgProblem('role_assignment_forbidden', 403);
        }
        $claims = $this->claims->capture($request);

        return $this->commands->remote(
            $request, $actor,
            fn (string $operation): array => $this->invitations->issue($claims, $operation, $input),
            fn (array $receipt): array => ['status' => 201, 'body' => $this->invitations->store($claims, $input, $receipt)],
            function () use ($input, $actor): void {
                if (isset($input['department_id']) && $this->read->one('departments', $input['department_id'])['company_id'] !== $actor->companyId) {
                    throw new OrgProblem('resource_not_found', 404);
                }
            },
        );
    }
}
