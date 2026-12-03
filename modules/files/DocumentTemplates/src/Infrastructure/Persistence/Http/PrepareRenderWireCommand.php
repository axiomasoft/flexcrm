<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Http;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderRequestDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\RenderQueue;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\PgRenderAdmission;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Vaulter\RenderActor;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use LogicException;

final class PrepareRenderWireCommand implements AuthorizerInterface
{
    /** @var array{ScopeContext,RenderRequestDto,string,string,?string}|null */
    private ?array $prepared = null;

    public function __construct(
        private readonly AuthorizerInterface $host,
        private readonly RenderEntitlements $entitlements,
        private readonly RenderQueue $queue,
        private readonly PgRenderAdmission $admission,
        private readonly TenantSqlGuard $guard,
        private readonly JcsCanonicalizer $jcs,
    ) {}

    public function authorize(WireCall $call, ScopeContext $scope): AuthzSnapshot
    {
        if ($call->context->issuerCell !== 'crm') {
            throw new WireError('issuer_forbidden', 403, 'A verified CRM caller is required.');
        }
        $this->prepared = null;
        $proof = $this->host->authorize($call, $scope);
        try {
            RenderActor::forScope($scope);
            $limit = $this->entitlements->storageLimit($scope->accountId, $proof->policyEpoch);
            $payload = $call->payload();
            if (isset($payload->idempotency_key) && $payload->idempotency_key !== $call->idempotencyKey) {
                throw DocumentTemplatesProblems::fromCode('invalid_render_request');
            }
            $payload->idempotency_key = $call->idempotencyKey;
            $request = RenderRequestDto::fromObject($payload, $this->jcs);
            $job = (string) Str::uuid7();
            $this->prepared = [$scope, $request, $job, $this->queue->seal($scope, $job), $limit];
        } catch (DomainProblem $failure) {
            throw self::problem($failure);
        } catch (InvalidArgumentException|JsonException) {
            throw new WireError('invalid_render_request', 422, 'Invalid document render request.');
        }

        return $proof;
    }

    public function append(WireCall $call, ConnectionInterface $db): WireResult
    {
        if (!$db instanceof Connection || $this->prepared === null) {
            throw new LogicException('Render admission requires its prepared Files transaction.');
        }
        [$scope, $request, $job, $envelope, $limit] = $this->prepared;
        try {
            $receipt = $this->guard->within($db, $scope, fn () =>
                $this->admission->append($db, $scope, $request, $job, $envelope, $limit, trace: $call->traceparent));
        } catch (DomainProblem $failure) {
            throw self::problem($failure);
        }

        return WireResult::applied((object) $receipt->fields(), 202);
    }

    private static function problem(DomainProblem $failure): WireError
    {
        $code = $failure->legacyV1Code() ?? $failure->errorCode;

        return new WireError($code, $failure->httpStatus(), 'Document render admission was refused.', $failure->isRetryable());
    }
}
