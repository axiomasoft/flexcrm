<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Wire;

use Closure;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Actions\SelectRevisionAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\SelectRevisionInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Http\Request;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tenant\Data\Context\Selection;
use Throwable;
use Vaulter\Documents\Exceptions\DocumentRevisionNotFoundException;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;

#[Operation(id: 'files.nodes.resolve_pointer_wire', transactional: false, summary: 'Recheck the signed reader and resolve a published revision.')]
#[ExposeWire(path: '/internal/v1/files/nodes/resolve-pointer', allowedCallers: ['crm', 'messenger', 'feed'], mutation: false)]
final readonly class ResolvePointerWireHandler
{
    public const string PATH = '/internal/v1/files/nodes/resolve-pointer';

    public function __construct(private SelectRevisionAction $revisions, private WireProtocol $protocol) {}

    public static function operation(): WireOperation
    {
        return new WireOperation('files.nodes.resolve_pointer_wire', 'POST', self::PATH, mutation: false);
    }

    #[\NoDiscard]
    public function execute(Request $request): Response
    {
        return self::dispatch($request, $this->protocol, self::operation(),
            fn (FilesDrivePrincipal $actor, SelectRevisionInput $input) => WireResult::applied((object) $this->revisions->resolve($actor, $input)));
    }

    /** The receiver uses its own nonce store after tenant selection. Never accept a caller-provided principal. */
    public static function dispatch(Request $request, WireProtocol $protocol, WireOperation $operation, Closure $work): Response
    {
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
            $call = $protocol->verifyRequest($wire, $operation);
        } catch (WireError $error) {
            $reply = $protocol->rejectRequest($wire, $error);

            return new Response($reply->body, $reply->status, $reply->headers);
        }
        try {
            $input = self::validate($call);
            if (!$request->isSecure() || $request->getRequestUri() !== $operation->path || $request->method() !== 'POST'
                || !$request->attributes->get(CellHttpTenantAdmission::SELECTION_ATTRIBUTE) instanceof Selection) {
                throw new WireError('invalid_pointer_transport', 403, 'A verified Files transport is required.');
            }
            [$scope, $actor] = RequireFilesScope::resolve($request);
            $signed = $call->context;
            if (!$actor instanceof FilesDrivePrincipal || $request->attributes->get(FilesDrivePrincipal::class) !== $actor
                || $actor->scope !== $scope || !$scope->verifyBinding
                || $scope->binding?->recoveryGeneration === null || $scope->accountId !== $signed->accountId
                || $scope->incarnation !== $signed->incarnation || $scope->actorId !== $signed->actorId
                || $scope->scopeMode !== $signed->scopeMode || $scope->scopeId !== $signed->scopeId
                || $scope->visibleScopeIds !== [$signed->scopeId] || $scope->activeRoleId !== $signed->activeRoleId
                || $scope->activeRoleSlug !== $signed->activeRoleSlug
                || $actor->versions['role_revision'] !== $signed->roleRevision || $actor->versions['policy_epoch'] !== $signed->policyEpoch
                || $actor->versions['access_epoch'] !== $signed->accessEpoch || $actor->versions['org_epoch'] !== $signed->orgEpoch
                || !$actor->can($operation->mutation ? FilesDrivePrincipal::WRITE : FilesDrivePrincipal::READ)) {
                throw new WireError('invalid_tenant_binding', 403, 'A matching Files authorization is required.');
            }
            if ($signed->issuedAtUnixMs + $call->admittedBudgetMs <= microtime(true) * 1000) {
                throw new WireError('deadline_exceeded', 504, 'The Files deadline expired.', true);
            }
            $result = $work($actor, $input, $call);
            if (!$operation->mutation && $call->deadline->remainingMs() < 1) {
                throw new WireError('deadline_exceeded', 504, 'The Files deadline expired.', true);
            }
            $reply = $protocol->response($call, $result);
        } catch (WireError $error) {
            $reply = $protocol->response($call, $protocol->failure($error, $call->traceparent));
        } catch (HttpException|NodeNotFoundException|DocumentRevisionNotFoundException|PermissionDeniedException|ProfileRestrictionException $error) {
            $status = match (true) {
                $error instanceof HttpException => $error->getStatusCode(),
                $error instanceof PermissionDeniedException, $error instanceof ProfileRestrictionException => 403,
                default => 404,
            };
            $reply = $protocol->response($call, $protocol->failure(
                new WireError('revision_refused', $status, 'The requested revision is unavailable.'), $call->traceparent));
        } catch (Throwable $error) {
            $busy = $error instanceof PDOException && in_array($error->errorInfo[0] ?? null, ['55P03', '40P01'], true);
            $reply = $protocol->response($call, $protocol->failure(
                new WireError('revision_unavailable', $busy ? 409 : 503, 'Retry the original Files operation.', true),
                $call->traceparent, $busy || !$operation->mutation ? WireOutcome::NotApplied : WireOutcome::Unknown));
        }

        return new Response($reply->body, $reply->status, $reply->headers);
    }

    public static function validate(WireCall $call): SelectRevisionInput
    {
        $body = $call->payload();
        $identity = $call->context;
        $retain = $call->operation->mutation;
        $purpose = match ($identity->issuerCell) {
            'crm' => 'task_result',
            'messenger' => 'message_attachment',
            'feed' => $retain ? null : 'feed_post_subject',
            default => null,
        };
        if ($identity->audienceCell !== 'files' || $identity->scopeMode !== ScopeMode::Scoped || $identity->scopeId === null
            || $identity->activeRoleId === null || $identity->activeRoleSlug === null
            || min($identity->roleRevision, $identity->accessEpoch, $identity->orgEpoch, $identity->policyEpoch) < 1
            || $purpose === null || ($body->purpose ?? null) !== $purpose
            || $call->operation != ($retain ? RetainRevisionWireHandler::operation() : self::operation())) {
            throw new WireError('invalid_pointer_scope', 403, 'The signed caller cannot use this operation.');
        }
        $fields = $retain ? ['nodeId', 'revisionId', 'operationId', 'purpose'] : ['nodeId', 'mode', 'purpose', 'revisionId'];
        if (array_diff(array_keys((array) $body), $fields) || !is_string($body->nodeId ?? null)
            || (property_exists($body, 'revisionId') && !is_string($body->revisionId))
            || ($retain && (($body->operationId ?? null) !== $call->operationId || $call->idempotencyKey === null))
            || (!$retain && !is_string($body->mode ?? null))) {
            throw new WireError('invalid_revision_input', 422, 'Invalid revision input.');
        }
        try {
            $input = SelectRevisionAction::INPUT;

            return new $input($body->nodeId, $retain ? 'pin' : $body->mode, $purpose, $body->revisionId ?? null);
        } catch (UnprocessableEntityHttpException) {
            throw new WireError('invalid_revision_input', 422, 'Invalid revision input.');
        }
    }
}
