<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\OfficeCollab\Contracts\PermissionVersionBumpPort;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final readonly class BumpPermissionVersionController
{
    public const string PATH = '/internal/v1/files/acl/bump-permission-version';
    public const string OPERATION = 'files.acl.bump_permission_version';

    public function __construct(private Container $container, private PermissionVersionBumpPort $versions) {}

    public function __invoke(Request $request): Response
    {
        if (!$this->container->bound(WireKernel::class)) {
            return new JsonResponse(['code' => 'wire_unavailable'], 503);
        }
        $result = $this->container->make(WireKernel::class)->handle(
            new WireRequest($request->method(), $request->getPathInfo(), $request->headers->all(), $request->getContent()),
            new WireOperation(self::OPERATION, 'POST', self::PATH),
            $this->bump(...),
        );

        return new Response($result->body, $result->status, $result->headers);
    }

    private function bump(WireCall $call, ConnectionInterface $db, AuthzSnapshot $authorization): WireResult
    {
        $company = $call->context->companyId;
        if (!PermissionScope::isUuid($company) || !in_array($call->context->issuerCell, ['crm', 'central'], true)) {
            throw new WireError('issuer_forbidden', 403, 'A verified CRM or Central company scope is required.');
        }

        $payload = $call->payload();
        $vector = $payload->scope_vector ?? null;
        $target = $payload->target_id ?? null;
        if (!is_string($vector) || ($target !== null && !is_string($target))) {
            throw new WireError('invalid_permission_scope', 422, 'Invalid collaboration permission scope.');
        }
        try {
            $scope = PermissionScope::forVector($vector, $target, $vector === 'subject' ? 'org_user' : null);
        } catch (InvalidArgumentException) {
            throw new WireError('invalid_permission_scope', 422, 'Invalid collaboration permission scope.');
        }

        // WireKernel verified the binding and installed the active company GUC before invoking the handler.
        $db->selectOne("SELECT pg_catalog.set_config('vaulter.tenant_id', ?, true)", [$company], false);
        try {
            $changed = $this->versions->bump($db, $company, $scope, waitForFence: false);
        } catch (QueryException $failure) {
            if ((string) $failure->getCode() !== '55P03') {
                throw $failure;
            }
            throw new WireError('collaboration_fence_busy', 409, 'Retry the collaboration permission bump.', true);
        }

        return WireResult::applied((object) ['scope_key' => $scope->key(), 'version' => $changed->version]);
    }
}
