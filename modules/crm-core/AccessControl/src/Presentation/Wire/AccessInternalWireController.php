<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Wire;

use App\Tenancy\OrgScopeExtensionDecoder;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\AccessControl\Application\AccessBatchEvaluator;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessInput;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Throwable;

final readonly class AccessInternalWireController
{
    private const string PREFIX = '/internal/v1/access/';

    public const array ROUTES = [
        'evaluate' => 'evaluate',
        'check_batch' => 'check_batch',
        'fetch-entity-snapshot' => 'fetch_entity_snapshot',
    ];

    public function __construct(
        private WireProtocol $wire,
        private ControlPlaneIdentityWireClient $transport,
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
                throw AccessBatchEvaluator::unavailable();
            }
            if (($record['incarnation'] ?? null) !== $context->incarnation || $context->companyMode->isSystem()
                || $context->companyId === null || $context->activeRoleId === null || $context->activeRoleSlug === null) {
                throw new WireError('tenant_scope_mismatch', 403, 'The signed context does not match the tenant route.');
            }
            $scope = new ExtensionRef(OrgScopeExtensionDecoder::TYPE, OrgScopeExtensionDecoder::VERSION, true, [
                'companyId' => $context->companyId, 'companyMode' => $context->companyMode->value,
                'activeRoleId' => $context->activeRoleId, 'activeRoleSlug' => $context->activeRoleSlug,
                'orgEpoch' => (string) $context->orgEpoch, 'actorId' => $context->actorId,
            ]);
            $selection = Selection::tenant(new IsolationIdentity('account', $context->accountId), new ProfileRef('laravel-pg-database', 1),
                [$scope], new BindingExpectation($record['resource_ref'], $context->incarnation, $record['route_revision']));
            $request->attributes->set(self::class, $call);

            return $selection;
        } catch (WireError $error) {
            throw new AccessWireAdmissionFailure($this->error($error, $call));
        } catch (Throwable) {
            throw new AccessWireAdmissionFailure($this->error(AccessBatchEvaluator::unavailable(), $call));
        }
    }

    public function __invoke(Request $request): Response
    {
        try {
            $call = $request->attributes->get(self::class);
            if ($call instanceof WireCall) {
                $this->transport->refuseInsideTransaction();
            } else {
                $call = $this->verify($request);
            }
        } catch (WireError $error) {
            return $this->error($error);
        } catch (Throwable) {
            return $this->error(AccessBatchEvaluator::unavailable());
        }

        try {
            $this->assertIssuer($call);
            $nonce = 'access:wire:'.$call->context->issuerCell.':'.$call->context->nonce;
            if (!$this->cache->store('central')->add($nonce, true, 65)) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            $result = WireResult::applied((object) $this->dispatch($call));
        } catch (OrgProblem) {
            $result = $this->wire->failure(new WireError('validation_failed', 422, 'Invalid access Wire input.'), $call->traceparent);
        } catch (WireError $error) {
            $result = $this->wire->failure($error->status >= 500 ? AccessBatchEvaluator::unavailable() : $error, $call->traceparent);
        } catch (Throwable) {
            $result = $this->wire->failure(AccessBatchEvaluator::unavailable(), $call->traceparent);
        }

        try {
            return $this->response($this->wire->response($call, $result));
        } catch (Throwable) {
            return $this->response($this->wire->badRequest(AccessBatchEvaluator::unavailable()));
        }
    }

    private function verify(Request $request): WireCall
    {
        $this->transport->refuseInsideTransaction();
        $path = $request->getPathInfo();
        if (!self::matches($request)) {
            throw new WireError('resource_not_found', 404, 'Unknown access operation.');
        }
        if (strlen($request->getContent()) > 100_000) {
            throw new WireError('payload_too_large', 413, 'Access Wire payload exceeds its maximum size.');
        }
        $operation = new WireOperation('crm-core.access.'.self::ROUTES[basename($path)], 'POST', $path, mutation: false);

        return $this->wire->verifyRequest($this->request($request), $operation);
    }

    private function assertIssuer(WireCall $call): void
    {
        $issuers = $call->operation->name === 'crm-core.access.fetch_entity_snapshot'
            ? ['office-files'] : ['office-files', 'comms-social', 'ai-gateway'];
        if (!in_array($call->context->issuerCell, $issuers, true)) {
            throw new WireError('issuer_forbidden', 403, 'The authenticated issuer cannot call this access operation.');
        }
    }

    private function error(WireError $error, ?WireCall $call = null): Response
    {
        $error = $error->status >= 500 ? AccessBatchEvaluator::unavailable() : $error;
        if ($call !== null) {
            try {
                return $this->response($this->wire->response($call, $this->wire->failure($error, $call->traceparent)));
            } catch (Throwable) {
                $error = AccessBatchEvaluator::unavailable();
            }
        }

        return $this->response($this->wire->badRequest($error));
    }

    private function dispatch(WireCall $call): array
    {
        $payload = get_object_vars($call->payload());
        if ($call->operation->name === 'crm-core.access.fetch_entity_snapshot') {
            [$type, $id] = AccessInput::snapshot($payload);

            return $this->access->entitySnapshot($call->context, $type, $id, $call->deadline);
        }
        $check = $call->operation->name === 'crm-core.access.evaluate' ? AccessInput::check($payload) : null;
        $checks = $check === null ? AccessInput::batch($payload) : ['single' => $check];
        $decision = $this->access->evaluateWire($call->context, $checks, $check['expected_access_epoch'] ?? null, $call->deadline);
        if ($check !== null) {
            return $decision['results']['single'] + array_intersect_key($decision, array_flip(['access_epoch', 'role_revision', 'policy_epoch']));
        }
        $results = [];
        foreach ($decision['results'] as $ref => $item) {
            $results[$ref] = ['allowed' => $item['allowed'], 'deny_reason' => $item['deny_reason']];
        }

        return ['results' => (object) $results, 'access_epoch' => $decision['access_epoch'], 'evaluated_at' => $decision['evaluated_at']];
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
}

final class AccessWireAdmissionFailure extends RuntimeException
{
    public function __construct(private readonly Response $response)
    {
        parent::__construct('Access Wire admission failed.', $response->getStatusCode());
    }

    public function render(): Response
    {
        return $this->response;
    }
}
