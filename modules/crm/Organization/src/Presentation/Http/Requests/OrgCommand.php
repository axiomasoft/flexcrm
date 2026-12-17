<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Requests;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexChassis\Outbox\Intent\CustodyCasConflictException;
use FlexChassis\Outbox\Intent\CustodyDigestMismatchException;
use FlexChassis\Outbox\Intent\CustodyEffectRecord;
use FlexChassis\Outbox\Intent\RemoteCustodyEffectStore;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Application\Ports\SerializableOrgTransaction;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Application\Quotas\ThreePhaseSeatCustodyService;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\Organization\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class OrgCommand
{
    public const string TABLE = 'org_rest_wire_commands';

    private WireCommandStore $commands;

    public function __construct(
        private OrgTransaction $transactions,
        private PgConnectionResolver $connections,
        private OrgHttpContext $context,
        private OrgMutationPolicy $policy,
        private UuidGenerator $uuids,
        private CacheFactory $caches,
        private ControlPlaneIdentityWireClient $wire,
        private RemoteCustodyEffectStore $effects = new RemoteCustodyEffectStore(rejectFloats: true),
    ) {
        $this->commands = new WireCommandStore('org', self::TABLE, sharedControlDatabase: false);
    }

    /** Map owner authorization failures before Laravel renders the HTTP response. */
    public static function projectWireProblem(callable $work): mixed
    {
        try {
            return $work();
        } catch (WireError $error) {
            throw OrganizationProblems::fromCode(str_replace('.', '_', $error->errorCode), $error->status, $error->retryable);
        }
    }

    /** The callback performs tenant SQL only and returns an allowlisted result. */
    public function local(
        Request $request,
        OrgActorContext $actor,
        callable $mutate,
        bool $serializable = false,
        ?callable $authorize = null,
        ?callable $projectReplay = null,
    ): Response {
        $work = function () use ($request, $actor, $mutate, $authorize, $projectReplay): array {
            $call = $this->lock($request, $actor);
            if ($authorize !== null) {
                $authorize();
            }
            if ($replay = $this->replay($call)) {
                return [$projectReplay === null ? $replay : $projectReplay($replay), true];
            }

            return [$this->remember($call, $mutate($call->operationId, $call->idempotencyKey)), false];
        };
        if ($serializable && !$this->transactions instanceof SerializableOrgTransaction) {
            throw OrganizationProblems::fromCode('tenant_authority_unavailable', 503);
        }
        $receipt = $serializable ? $this->transactions->runSerializable($work) : $this->transactions->run($work);
        if ($projectReplay !== null && ($receipt[0]['body'] ?? null) === []) {
            $receipt[0]['body'] = (object) [];
        }

        return $this->response(...$receipt);
    }

    /** Persist a company and its capacity reference in the same transaction as the command receipt. */
    public function companyCapacity(
        Request $request, OrgActorContext $actor, array $claims, ThreePhaseSeatCustodyService $custody,
        callable $prepare, callable $finalize,
    ): Response {
        [$call, $replay] = $this->transactions->run(function () use ($request, $actor): array {
            $call = $this->lock($request, $actor);

            return [$call, $this->replay($call)];
        });
        if ($replay !== null) {
            return $this->response($replay, true);
        }
        $receipt = null;
        try {
            $applied = $custody->acquire($claims, $call->idempotencyKey, 'org.companies.max', null, $call->inputHash->value,
                function () use ($request, $actor, $prepare): void {
                    $this->lock($request, $actor);
                    $prepare();
                },
                function (string $company, string $allocation) use ($request, $actor, $finalize, &$receipt): void {
                    $call = $this->lock($request, $actor);
                    $receipt = $this->remember($call, $finalize($company, $allocation));
                },
            );
        } catch (WireError|DomainProblem $error) {
            $rawCode = $error instanceof DomainProblem ? ($error->legacyV1Code() ?? $error->errorCode) : $error->errorCode;
            $code = $rawCode === 'idempotency_payload_mismatch' ? 'idempotency_key_conflict' : $rawCode;
            throw OrganizationProblems::fromCode($code, ($error instanceof DomainProblem ? $error->httpStatus() : $error->status), ($error instanceof DomainProblem ? $error->isRetryable() : $error->retryable));
        }
        if ($applied && $receipt !== null) {
            return $this->response($receipt, false);
        }
        $receipt = $this->transactions->run(fn (): ?array => $this->replay($this->lock($request, $actor)));

        return $this->response($receipt ?? throw OrganizationProblems::fromCode('tenant_authority_unavailable', 503, true), true);
    }

    /**
     * Reserve a stable operation ID before calling an idempotent remote authority. An uncertain
     * result remains reserved and a retry uses the same operation ID and remote idempotency key.
     */
    public function remote(
        Request $request,
        OrgActorContext $actor,
        callable $invoke,
        callable $finalize,
        ?callable $prepare = null,
    ): Response {
        $this->wire->refuseInsideTransaction();
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $operation = $request->route()->getName();
        $key = $this->commandKey($actor, $proof, OrgRequest::key($request));
        try {
            $store = $this->caches->store('tenant')->getStore();
            if (!$store instanceof LockProvider) {
                throw OrganizationProblems::fromCode('tenant_authority_unavailable', 503, true);
            }
            $lock = $store->lock('org:remote:'.$actor->accountId.':'.$operation.':'.$key, 10);
            $acquired = $lock->get();
        } catch (\Exception) {
            throw OrganizationProblems::fromCode('tenant_authority_unavailable', 503, true);
        }
        if (!$acquired) {
            throw OrganizationProblems::fromCode('command_in_progress', 409, true);
        }

        try {
            return $this->executeRemote($request, $actor, $invoke, $finalize, $prepare);
        } finally {
            try {
                $lock->release();
            } catch (\Exception $error) {
                report($error);
            }
        }
    }

    private function executeRemote(
        Request $request,
        OrgActorContext $actor,
        callable $invoke,
        callable $finalize,
        ?callable $prepare,
    ): Response {
        [$replay, $effect] = $this->transactions->run(function () use ($request, $actor, $prepare): array {
            $call = $this->lock($request, $actor);
            if ($replay = $this->replay($call)) {
                return [$replay, null];
            }
            if ($prepare !== null) {
                $prepare();
            }
            try {
                $effect = $this->effects->prepareOperation(
                    $this->connections->connection(), $actor->accountId, $actor->companyId, $call->operation->name,
                    $call->idempotencyKey, [
                        'actor_id' => $call->context->actorId, 'role_id' => $call->context->activeRoleId,
                        'company_mode' => $call->context->scopeMode->value, 'digest' => $call->inputHash->value,
                    ],
                )['record'];
            } catch (CustodyDigestMismatchException|CustodyCasConflictException) {
                throw OrganizationProblems::fromCode('idempotency_key_conflict', 409);
            }

            return [null, $effect];
        });
        if (!$effect instanceof CustodyEffectRecord) {
            return $this->response($replay, true);
        }
        $result = $invoke($effect->operationId);
        [$receipt, $replayed] = $this->transactions->run(function () use ($request, $actor, $effect, $result, $finalize): array {
            $call = $this->lock($request, $actor);
            if ($replay = $this->replay($call)) {
                return [$replay, true];
            }
            $receipt = $this->remember($call, $finalize($result, $effect->operationId));
            $completion = $this->effects->finalizeCas($this->connections->connection(), $effect->id, $effect->scopeId,
                $effect->status, $effect->operationId, 'completed', remoteStatus: $receipt['status']);
            if (!$completion->isSucceeded()) {
                throw OrganizationProblems::fromCode('command_in_progress', 409, true);
            }

            return [$receipt, false];
        });

        return $this->response($receipt, $replayed);
    }

    private function lock(Request $request, OrgActorContext $actor): WireCall
    {
        $key = OrgRequest::key($request);
        $payload = OrgRequest::body($request);
        $scope = $this->transactions->scope();
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $operation = new WireOperation($request->route()->getName(), $request->method(), '/internal/v1/org/rest-command');
        $context = WireContext::fromClaims([
            'account_id' => $scope->accountId, 'incarnation' => $scope->incarnation,
            'company_id' => $actor->companyId, 'company_mode' => $actor->companyMode,
            'actor_id' => $actor->actorId, 'active_role_id' => $actor->activeRoleId,
            'active_role_slug' => $scope->activeRoleSlug, 'role_revision' => $proof->roleRevision(),
            'policy_epoch' => $proof->policyEpoch(), 'org_epoch' => $proof->orgEpoch(), 'access_epoch' => $proof->accessEpoch(),
            'issuer_cell' => 'crm', 'audience_cell' => 'crm', 'issued_at_unix_ms' => 0,
            'nonce' => str_repeat('0', 32), 'hop_count' => 0,
        ], new WireHeaderConfig(
            'FlexCrm', 'crm', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central',
            scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode',
        ));
        $digest = JcsDigest::ofCanonical(
            (new \FlexChassis\Wire\Jcs\JcsCanonicalizer())->canonicalize(json_encode([
                'path' => $request->getPathInfo(), 'if_match' => $request->header('If-Match'),
                'body' => json_decode($payload, flags: JSON_THROW_ON_ERROR),
            ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true),
        );
        // Bind client keys to this principal before handing them to a shared command table.
        $key = $this->commandKey($actor, $proof, $key);
        $call = new WireCall($operation, $this->uuids->nextUuidV7(), $key, $context, $digest, 2000,
            WireDeadlineBudget::start(2000), $actor->traceparent ?? '', '', $payload);

        $db = $this->connections->connection();
        $this->commands->tryLock($db, $call);
        $this->context->assertActive($actor, fence: true);
        $this->policy->assertEpochs($actor, $proof);

        return $call;
    }

    private function commandKey(OrgActorContext $actor, AccessProof $proof, string $key): string
    {
        return hash('sha256', implode(':', [$proof->principalType(), $proof->principalId(), $actor->actorId, $key]));
    }

    private function replay(WireCall $call): ?array
    {
        try {
            $result = $this->commands->observeReplay($this->connections->connection(), $call);
        } catch (WireError $error) {
            if (in_array($error->errorCode, ['idempotency_payload_mismatch', 'idempotency_scope_mismatch'], true)) {
                throw OrganizationProblems::fromCode('idempotency_key_conflict', 409);
            }
            throw $error;
        }

        return $result?->data === null ? null : get_object_vars($result->data);
    }

    private function remember(WireCall $call, array $receipt): array
    {
        $stored = $receipt;
        unset($stored['body']['plain_text_token']);
        $this->commands->remember($this->connections->connection(), $call, WireResult::applied((object) $stored));

        return $receipt;
    }

    private function response(array $receipt, bool $replayed): Response
    {
        $headers = $replayed ? ['FlexCrm-Idempotency-Replayed' => 'true'] : [];
        if (isset($receipt['etag'])) {
            $headers['ETag'] = $receipt['etag'];
        }
        if ($receipt['status'] === 204) {
            return new Response('', 204, $headers);
        }

        return new JsonResponse($receipt['body'], $receipt['status'], $headers + ['Cache-Control' => 'no-store']);
    }
}
