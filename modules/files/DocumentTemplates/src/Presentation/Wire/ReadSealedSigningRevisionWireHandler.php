<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Presentation\Wire;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SealRenderedRevisionRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesWireReceiver;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\Selection;
use Throwable;

#[Operation(
    id: 'files.signing.sealed_revision.read',
    mutation: false,
    transactional: false,
    summary: 'Verify an exact sealed signing revision and its SHA-256 digest for Workflows',
)]
#[ExposeWire(path: '/internal/v1/files/signing/sealed-revisions/read', allowedCallers: ['crm'], mutation: false)]
final readonly class ReadSealedSigningRevisionWireHandler
{
    public const string PATH = '/internal/v1/files/signing/sealed-revisions/read';
    public const string OPERATION = 'files.signing.sealed_revision.read';

    public function __construct(
        private Container $container,
        private SealRenderedRevisionRepository $seals,
        private ?WireProtocol $protocol = null,
    ) {}

    public static function operation(): WireOperation
    {
        return new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false);
    }

    #[\NoDiscard]
    public function __invoke(Request $request): Response
    {
        $protocol = $this->protocol ?? FilesWireReceiver::protocol($this->container, requireReadReplayProtection: false);
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            foreach ($values as $value) {
                if (!is_string($value)) {
                    return new Response('', 400, ['Cache-Control' => 'no-store']);
                }
                $headers[(string) $name][] = $value;
            }
        }
        $wire = new WireRequest($request->getRealMethod(), $request->getPathInfo(), $headers, $request->getContent());
        try {
            $call = $protocol->verifyRequest($wire, self::operation());
        } catch (WireError $error) {
            $reply = $protocol->rejectRequest($wire, $error);

            return new Response($reply->body, $reply->status, $reply->headers + ['Cache-Control' => 'no-store']);
        }

        try {
            $payload = self::validate($call);
            if (!$request->isSecure() || $request->getRequestUri() !== self::PATH || $request->method() !== 'POST'
                || !$request->attributes->get(CellHttpTenantAdmission::SELECTION_ATTRIBUTE) instanceof Selection) {
                throw new WireError('invalid_sealed_revision_transport', 403, 'A verified Files transport is required.');
            }
            [$scope] = RequireFilesScope::resolve($request);
            $signed = $call->context;
            if (!$scope->verifyBinding
                || $scope->binding?->recoveryGeneration === null
                || $scope->accountId !== $signed->accountId
                || $scope->incarnation !== $signed->incarnation
                || $scope->scopeMode !== $signed->scopeMode
                || $scope->scopeId !== $signed->scopeId
                || $scope->visibleScopeIds !== [$signed->scopeId]
                || $scope->actorId !== $signed->actorId
                || $scope->activeRoleId !== $signed->activeRoleId) {
                throw new WireError('invalid_tenant_binding', 403, 'A matching Files tenant binding is required.');
            }
            if ($signed->issuedAtUnixMs + $call->admittedBudgetMs <= microtime(true) * 1000) {
                throw new WireError('deadline_exceeded', 504, 'The Files deadline expired.', true);
            }

            $data = $this->seals->readSealed(
                scope: $scope,
                nodeId: $payload['nodeId'],
                revisionKind: $payload['revisionKind'],
                revisionRef: $payload['revisionRef'],
                digest: $payload['digest'],
            );
            $reply = $protocol->response($call, WireResult::applied((object) $data, 200));
        } catch (WireError $error) {
            $reply = $protocol->response($call, $protocol->failure($error, $call->traceparent));
        } catch (DomainProblem $problem) {
            $reply = $protocol->response($call, $protocol->failure(
                new WireError($problem->legacyV1Code() ?? $problem->errorCode, $problem->httpStatus(), 'Sealed revision verification failed.'),
                $call->traceparent,
            ));
        } catch (Throwable) {
            $reply = $protocol->response($call, $protocol->failure(
                new WireError('sealed_revision_unavailable', 503, 'Sealed revision verification unavailable.', true),
                $call->traceparent,
                WireOutcome::NotApplied,
            ));
        }

        return new Response($reply->body, $reply->status, $reply->headers + ['Cache-Control' => 'no-store']);
    }

    /** @return array{nodeId: string, revisionKind: 'file'|'document', revisionRef: string, digest: string} */
    private static function validate(WireCall $call): array
    {
        $ctx = $call->context;
        if ($ctx->issuerCell !== 'crm'
            || $ctx->audienceCell !== 'files'
            || $ctx->scopeMode !== ScopeMode::Scoped
            || $ctx->scopeId === null
            || $ctx->activeRoleId === null
            || $ctx->activeRoleSlug === null
            || min($ctx->roleRevision, $ctx->accessEpoch, $ctx->orgEpoch, $ctx->policyEpoch) < 1) {
            throw new WireError('issuer_forbidden', 403, 'A verified CRM caller is required.');
        }

        $body = (array) $call->payload();
        if (array_diff(array_keys($body), ['nodeId', 'revisionKind', 'revisionRef', 'digest'])
            || count($body) !== 4
            || !self::isUuid($body['nodeId'] ?? null)
            || !self::isUuid($body['revisionRef'] ?? null)
            || !in_array($body['revisionKind'] ?? null, ['file', 'document'], true)
            || !is_string($body['digest'] ?? null)
            || preg_match('/\A[0-9a-f]{64}\z/', $body['digest']) !== 1) {
            throw new WireError('invalid_sealed_revision_input', 422, 'Invalid sealed revision input.');
        }

        return [
            'nodeId' => strtolower($body['nodeId']),
            'revisionKind' => $body['revisionKind'],
            'revisionRef' => strtolower($body['revisionRef']),
            'digest' => $body['digest'],
        ];
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) === 1;
    }
}
