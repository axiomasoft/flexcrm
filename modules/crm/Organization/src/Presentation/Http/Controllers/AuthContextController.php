<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use FlexCrm\Modules\Organization\Application\AccountSwitcherFacade;
use FlexCrm\Modules\Organization\Application\LocaleResolver;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepositoryPort;
use FlexCrm\Modules\Organization\Contracts\AccessProofContract;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgProblem;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\Organization\Presentation\Http\Resources\OrgResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class AuthContextController
{
    public function __construct(
        private OrgHttpContext $context,
        private OrgTransactionPort $transactions,
        private OrgDirectoryRepositoryPort $directory,
        private LocaleResolver $locale,
        private AccountSwitcherFacade $switcher,
    ) {}

    public function me(Request $request): JsonResponse
    {
        $actor = $this->context->actor($request, 'identity.me');
        $locale = $this->locale->resolve($actor);
        $proof = $request->attributes->get(AccessProofContract::REQUEST_ATTRIBUTE);
        $result = $this->transactions->run(function () use ($actor, $locale, $request, $proof): array {
            $row = $this->directory->profile($actor->actorId, OrgResource::PROFILE);
            if ($row === null) {
                throw new OrgProblem('membership_revoked', 403);
            }
            $row->locale = $locale;
            $row->profile_version = (int) $row->profile_version;

            return [
                'identity' => (new OrgResource(get_object_vars($row), OrgResource::PROFILE))->resolve($request),
                'account_id' => $actor->accountId, 'company_id' => $actor->companyId, 'company_mode' => $actor->companyMode,
                'locale' => $locale, 'active_role_id' => $actor->activeRoleId, 'session_epoch' => $proof->sessionEpoch(),
            ];
        });

        return new JsonResponse($result, 200, ['Cache-Control' => 'no-store']);
    }

    public function accounts(Request $request): JsonResponse
    {
        $this->context->actor($request, spa: true);

        return new JsonResponse($this->switcher->accounts($this->sessionHeaders($request)), 200, ['Cache-Control' => 'no-store']);
    }

    public function switchAccount(Request $request): JsonResponse
    {
        $this->context->actor($request, spa: true);
        $key = OrgRequest::key($request);
        $data = OrgRequest::input($request, [
            'account_id' => ['required', OrgRequest::UUID], 'company_id' => ['sometimes', 'nullable', OrgRequest::UUID],
        ]);

        return new JsonResponse($this->switcher->switchAccount($this->sessionHeaders($request), $key, $data), 200, ['Cache-Control' => 'no-store']);
    }

    private function sessionHeaders(Request $request): array
    {
        $headers = [];
        foreach (['Origin', 'Referer', 'X-XSRF-TOKEN', 'X-CSRF-TOKEN', 'traceparent'] as $name) {
            if ($request->headers->has($name)) {
                $headers[$name] = $request->headers->get($name);
            }
        }
        foreach (explode(';', $request->headers->get('Cookie', '')) as $pair) {
            $pair = trim($pair);
            if (str_starts_with($pair, 'flexcrm_session=') || str_starts_with($pair, 'XSRF-TOKEN=')) {
                $headers['Cookie'][] = $pair;
            }
        }
        if (!isset($headers['Cookie'])) {
            throw new OrgProblem('interactive_session_required', 403);
        }
        $headers['Cookie'] = implode('; ', $headers['Cookie']);

        return $headers;
    }
}
