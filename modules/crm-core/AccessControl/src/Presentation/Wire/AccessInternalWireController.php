<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Wire;

use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\AccessControl\Application\AccessBatchEvaluator;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessHttp;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessInput;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class AccessInternalWireController
{
    public const array ROUTES = [
        'evaluate' => 'evaluate',
        'check_batch' => 'check_batch',
    ];

    public function __construct(
        private WireProtocol $wire,
        private ControlPlaneIdentityWireClient $transport,
        private AccessBatchEvaluator $access,
        private CacheFactory $cache,
    ) {}

    public function __invoke(Request $request): Response
    {
        $path = $request->getPathInfo();
        $slug = basename($path);
        try {
            $this->transport->refuseInsideTransaction();
            if (!isset(self::ROUTES[$slug])) {
                throw new WireError('resource_not_found', 404, 'Unknown access operation.');
            }
            if (strlen($request->getContent()) > 100_000) {
                throw new WireError('payload_too_large', 413, 'Access Wire payload exceeds its maximum size.');
            }
            $operation = new WireOperation('crm-core.access.'.self::ROUTES[$slug], 'POST', '/internal/v1/access/'.$slug, mutation: false);
            $call = $this->wire->verifyRequest($this->request($request), $operation);
        } catch (WireError $error) {
            return $this->response($this->wire->badRequest($error->status >= 500 ? AccessBatchEvaluator::unavailable() : $error));
        } catch (Throwable) {
            return $this->response($this->wire->badRequest(AccessBatchEvaluator::unavailable()));
        }

        try {
            if (!in_array($call->context->issuerCell, ['office-files', 'comms-social', 'ai-gateway'], true)) {
                throw new WireError('issuer_forbidden', 403, 'The authenticated issuer cannot call access authority.');
            }
            $nonce = 'access:wire:'.$call->context->issuerCell.':'.$call->context->nonce;
            if (!$this->cache->store('central')->add($nonce, true, 65)) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            $result = WireResult::applied((object) $this->dispatch($request, $call, $slug));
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

    private function dispatch(Request $request, WireCall $call, string $slug): array
    {
        $context = $call->context;
        $proof = $request->attributes->get(OrgAccessProof::class);
        if (!$proof instanceof OrgAccessProof || $proof->accountId !== $context->accountId || $proof->companyId !== $context->companyId
            || $proof->actorId !== $context->actorId || $proof->roleId !== $context->activeRoleId
            || $proof->policyEpoch !== $context->policyEpoch || $proof->accessEpoch !== $context->accessEpoch
            || $proof->orgEpoch !== $context->orgEpoch || $proof->roleRevision !== $context->roleRevision) {
            throw new WireError('tenant_scope_mismatch', 403, 'Wire context does not match the admitted principal.');
        }
        $payload = get_object_vars($call->payload());
        $check = $slug === 'evaluate' ? AccessInput::check($payload) : null;
        $checks = $check === null ? AccessInput::batch($payload) : ['single' => $check];
        $decision = $this->access->evaluate($context, ...AccessHttp::principal($request, $proof),
            checks: $checks, expectedEpoch: $check['expected_access_epoch'] ?? null, deadline: $call->deadline);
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
