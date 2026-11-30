<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Controllers;

use FlexCrm\Modules\OrgStructure\Application\TokenManagementFacade;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgCommand;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRead;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Support\OpaqueCursorCodec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class AuthTokenController
{
    public function __construct(
        private OrgHttpContext $context,
        private OrgCommand $commands,
        private TokenManagementFacade $tokens,
        private ControlPlaneClaims $claims,
        private OpaqueCursorCodec $cursors,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->context->actor($request, spa: true);
        $scope = OrgRead::cursorScope($request, $actor, 'tokens');
        $limit = OrgRequest::limit($request);
        $cursor = $this->cursors->decode($request->query->all()['cursor'] ?? null, $scope);
        $rows = $this->tokens->list($this->claims->capture($request), $cursor, $limit);

        return new JsonResponse($this->cursors->page($rows, $limit, $scope, $cursor, static fn (array $row): array => ['token', $row['id']]),
            200, ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request): Response
    {
        $actor = $this->context->actor($request, spa: true);
        $data = OrgRequest::input($request, [
            'name' => 'required|string|max:100', 'abilities' => 'required|array|min:1|max:64',
            'abilities.*' => 'required|string|max:128|distinct:strict', 'ttl_seconds' => 'sometimes|required|integer|between:1,7776000',
        ]);
        $data += ['ttl_seconds' => 86400];
        if (!is_int($data['ttl_seconds'])) {
            throw new OrgProblem('validation_failed', 422);
        }
        $proof = $request->attributes->get(AccessProofContract::REQUEST_ATTRIBUTE);
        TokenManagementFacade::assertAbilities($data['abilities'], $proof->effectivePermissions());
        $claims = $this->claims->capture($request);

        return $this->commands->remote($request, $actor, fn (string $operation): array => $this->tokens->issue($claims, $operation, $data),
            static fn (array $token): array => ['status' => 201, 'body' => $token]);
    }

    public function destroy(Request $request, string $tokenId): Response
    {
        $actor = $this->context->actor($request, spa: true);
        $id = OrgRequest::id($tokenId);
        OrgRequest::input($request, []);
        $claims = $this->claims->capture($request);

        return $this->commands->remote($request, $actor, fn (string $operation) => $this->tokens->revoke($claims, $operation, $id),
            static fn (): array => ['status' => 204]);
    }
}
