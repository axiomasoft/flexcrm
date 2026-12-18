<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Wire;

use FlexChassis\Kernel\Problem\DomainProblem;
use App\Tenancy\OrgScopeExtensionDecoder;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Access\Application\AccessBatchEvaluator;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Access\Application\Validation\AccessCheckValidator;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Throwable;

final readonly class AccessWireEndpoint
{
    private const string PREFIX = '/internal/v1/access/';

    public const array ROUTES = [
        'evaluate' => 'evaluate',
        'check_batch' => 'check_batch',
        'fetch-entity-snapshot' => 'fetch_entity_snapshot',
    ];

    public function __construct(
        private WireProtocol $wire,
        private WireClient $client,
        private AccessBatchEvaluator $access,
        private CacheFactory $cache,
    ) {}

    public static function matches(Request $request): bool
    {
        $path = $request->getPathInfo();

        return $request->isMethod('POST') && str_starts_with($path, self::PREFIX)
            && isset(self::ROUTES[substr($path, strlen(self::PREFIX))]);
    }

    public function admit(Request $request): Selection
    {
        $call = null;
        try {
            $call = $this->verify($request);
            $this->assertIssuer($call);
            $context = $call->context;
            $record = $this->cache->store('central')->get('tenant-route:v1:'.$context->accountId);
            if (!is_array($record) || ($record['state'] ?? null) !== 'active'
                || !is_string($record['resource_ref'] ?? null) || !is_string($record['route_revision'] ?? null)) {
                throw self::unavailable();
            }
            if (($record['incarnation'] ?? null) !== $context->incarnation || $context->scopeMode->isSystem()
                || $context->scopeId === null || $context->activeRoleId === null || $context->activeRoleSlug === null) {
                throw new WireError('tenant_scope_mismatch', 403, 'The signed context does not match the tenant route.');
            }
            $scope = new ExtensionRef(OrgScopeExtensionDecoder::TYPE, OrgScopeExtensionDecoder::VERSION, true, [
                'companyId' => $context->scopeId, 'companyMode' => $context->scopeMode->value,
                'activeRoleId' => $context->activeRoleId, 'activeRoleSlug' => $context->activeRoleSlug,
                'orgEpoch' => (string) $context->orgEpoch, 'actorId' => $context->actorId,
            ]);
            $selection = Selection::tenant(
                new IsolationIdentity('account', $context->accountId),
                new ProfileRef('laravel-pg-database', 1),
                [$scope],
                new BindingExpectation($record['resource_ref'], $context->incarnation, $record['route_revision']),
            );
            $request->attributes->set(self::class, $call);

            return $selection;
        } catch (WireError $error) {
            throw new AccessWireAdmissionFailure($this->error($error, $call));
        } catch (Throwable) {
            throw new AccessWireAdmissionFailure($this->error(self::unavailable(), $call));
        }
    }

    public function handle(Request $request): Response
    {
        try {
            $call = $request->attributes->get(self::class);
            if ($call instanceof WireCall) {
                $this->client->refuseInsideTransaction();
            } else {
                $call = $this->verify($request);
            }
        } catch (WireError $error) {
            return $this->error($error);
        } catch (Throwable) {
            return $this->error(self::unavailable());
        }

        try {
            $this->assertIssuer($call);
            $nonce = 'access:wire:'.$call->context->issuerCell.':'.$call->context->nonce;
            if (!$this->cache->store('central')->add($nonce, true, 65)) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            $result = WireResult::applied((object) $this->dispatch($call));
        } catch (DomainProblem $error) {
            $wireError = $error->httpStatus() >= 500
                ? self::unavailable()
                : new WireError($error->errorCode, $error->httpStatus(), $error->getMessage() ?: $error->errorCode, $error->isRetryable());
            $result = $this->wire->failure($wireError, $call->traceparent);
        } catch (WireError $error) {
            $result = $this->wire->failure($error->status >= 500 ? self::unavailable() : $error, $call->traceparent);
        } catch (Throwable) {
            $result = $this->wire->failure(self::unavailable(), $call->traceparent);
        }

        try {
            return $this->response($this->wire->response($call, $result));
        } catch (Throwable) {
            return $this->response($this->wire->badRequest(self::unavailable()));
        }
    }

    private function verify(Request $request): WireCall
    {
        $this->client->refuseInsideTransaction();
        $path = $request->getPathInfo();
        if (!self::matches($request)) {
            throw new WireError('resource_not_found', 404, 'Unknown access operation.');
        }
        if (strlen($request->getContent()) > 100_000) {
            throw new WireError('payload_too_large', 413, 'Access Wire payload exceeds its maximum size.');
        }
        $operation = new WireOperation('crm.access.'.self::ROUTES[basename($path)], 'POST', $path, mutation: false);

        return $this->wire->verifyRequest($this->request($request), $operation);
    }

    private function assertIssuer(WireCall $call): void
    {
        $issuers = match ($call->operation->name) {
            'crm.access.evaluate', 'crm.access.check_batch' => ['files', 'comms', 'ai', 'messenger'],
            'crm.access.fetch_entity_snapshot' => ['files'],
            default => [],
        };
        if (!in_array($call->context->issuerCell, $issuers, true)) {
            throw new WireError('issuer_forbidden', 403, 'The authenticated issuer cannot call this access operation.');
        }
    }

    private function dispatch(WireCall $call): array
    {
        $payload = get_object_vars($call->payload());
        $context = new AccessEvaluationContext(
            $call->context->accountId,
            $call->context->incarnation,
            (string) $call->context->scopeId,
            $call->context->scopeMode,
            $call->context->actorId,
            (string) $call->context->activeRoleId,
            (string) $call->context->activeRoleSlug,
            $call->context->roleRevision,
            $call->context->policyEpoch,
            $call->context->accessEpoch,
            $call->context->orgEpoch,
            $call->deadline->remainingMs(...),
            $call->deadline->statementTimeoutMs(...),
        );
        if ($call->operation->name === 'crm.access.fetch_entity_snapshot') {
            [$type, $id] = AccessCheckValidator::snapshot($payload);

            return $this->access->entitySnapshot($context, $type, $id);
        }
        $check = $call->operation->name === 'crm.access.evaluate' ? AccessCheckValidator::check($payload) : null;
        $checks = $check === null ? AccessCheckValidator::batch($payload) : ['single' => $check];
        $decision = $this->access->evaluateWire($context, $checks, $check['expected_access_epoch'] ?? null);
        if ($check !== null) {
            return $decision['results']['single'] + array_intersect_key($decision, array_flip(['access_epoch', 'role_revision', 'policy_epoch']));
        }
        $results = [];
        foreach ($decision['results'] as $ref => $item) {
            $results[$ref] = ['allowed' => $item['allowed'], 'deny_reason' => $item['deny_reason']];
        }

        return ['results' => (object) $results, 'access_epoch' => $decision['access_epoch'], 'evaluated_at' => $decision['evaluated_at']];
    }

    private function error(WireError $error, ?WireCall $call = null): Response
    {
        $error = $error->status >= 500 ? self::unavailable() : $error;
        if ($call !== null) {
            try {
                return $this->response($this->wire->response($call, $this->wire->failure($error, $call->traceparent)));
            } catch (Throwable) {
                $error = self::unavailable();
            }
        }

        return $this->response($this->wire->badRequest($error));
    }

    private function request(Request $request): WireRequest
    {
        $headers = $request->headers->all();
        $name = strtolower($this->wire->headers->signature());
        if ($name === 'flexcrm-context-sig' && isset($headers['flexcrm-signature'])) {
            $legacy = $headers['flexcrm-signature'];
            if (count($legacy) !== 1 || (isset($headers[$name]) && $headers[$name] !== $legacy)) {
                throw new WireError('invalid_signature', 401, 'Conflicting Wire signatures.');
            }
            $headers[$name] = $legacy;
        }

        return new WireRequest($request->method(), $request->getPathInfo(), $headers, $request->getContent());
    }

    private function response(WireResponse $response): Response
    {
        return new Response($response->body, $response->status, $response->headers);
    }

    private static function unavailable(): WireError
    {
        return new WireError('acl_authority_unavailable', 503, 'The current access authority is unavailable.', true);
    }
}
