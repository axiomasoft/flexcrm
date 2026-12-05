<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Presentation\Wire;

use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\{WireError, WireOperation, WireOutcome, WireProtocol, WireRequest, WireResult};
use FlexCrm\Modules\ExternalEgress\Application\{ExecuteExternalSubmissionHandler, QueryRouteHealthHandler, ReconcileSubmissionHandler};
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Redis\RedisManager;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class ProxymaWireController
{
    public const PATH = '/internal/v1/proxyma/';
    public const OPERATIONS = [
        'verify-submission' => 'verify_submission',
        'execute-submission' => 'execute_submission',
        'reconcile-submission' => 'reconcile_submission',
        'route-health' => 'route_health',
    ];

    public function __construct(private WireProtocol $wire, private DatabaseManager $connections, private RedisManager $redis,
        private ExecuteExternalSubmissionHandler $execute, private ReconcileSubmissionHandler $reconcile,
        private QueryRouteHealthHandler $health) {}

    public function __invoke(Request $request): Response
    {
        $path = $request->getPathInfo();
        $wireRequest = new WireRequest($request->method(), $path, $request->headers->all(), $request->getContent());
        try {
            foreach ($this->connections->getConnections() as $connection) {
                if (TransactionState::isOpen($connection)) {
                    throw new WireError('wire_inside_transaction', 503, 'Construction Wire requires an outermost commit.', true);
                }
            }
            if (strlen($wireRequest->body) > 1_750_000) {
                throw new WireError('payload_too_large', 413, 'Construction Wire body exceeds its limit.');
            }
            $operation = self::OPERATIONS[substr($path, strlen(self::PATH))]
                ?? throw new WireError('invalid_operation', 404, 'Construction operation is unavailable.');
            $call = $this->wire->verifyRequest($wireRequest,
                new WireOperation('ai.proxyma.'.$operation, 'POST', $path, mutation: $operation === 'execute_submission' || $operation === 'reconcile_submission'));
        } catch (WireError $error) {
            $response = $this->wire->rejectRequest($wireRequest, $error);
            return new Response($response->body, $response->status, $response->headers);
        }

        try {
            $principal = $call->context;
            $prefix = 'proxyma.policy.project_defaults.';
            if ($principal->issuerCell !== 'crm' || $principal->audienceCell !== 'ai' || $principal->scopeId === null
                || $principal->scopeMode !== ScopeMode::Scoped
                || $principal->accountId !== config($prefix.'tenant_account_id')
                || $principal->incarnation !== config($prefix.'tenant_incarnation')) {
                throw new WireError('forbidden_issuer', 403, 'Construction egress requires the deployed CRM identity and company scope.');
            }
            $nonce = hash('sha256', $principal->accountId.':'.$principal->nonce);
            if (!$this->redis->connection()->set('proxyma:construction:nonce:'.$nonce, '1', 'EX', 310, 'NX')) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            $input = (array) $call->payload();
            $allowed = match ($operation) {
                'verify_submission' => ['payload_sha256', 'payload_base64', 'signature_base64'],
                'execute_submission' => ['permit_id', 'payload_sha256', 'payload_base64', 'signature_base64'],
                'reconcile_submission' => ['permit_id'],
                'route_health' => ['provider'],
            };
            if (count($input) !== count($allowed) || array_diff(array_keys($input), $allowed) !== []) {
                throw new InvalidArgumentException('Invalid Construction Wire payload.');
            }
            $data = match ($operation) {
                'verify_submission' => $this->execute->verify($input),
                'execute_submission' => $this->execute->execute($call, $input),
                'reconcile_submission' => $this->reconcile->execute($call, $input),
                'route_health' => $this->health->execute($call, $input),
            };
            $result = WireResult::applied((object) $data);
        } catch (Throwable $failure) {
            $problem = match (true) {
                $failure instanceof WireError => $failure,
                $failure instanceof InvalidArgumentException => new WireError('invalid_submission', 422, 'The submission or signature is invalid.'),
                default => new WireError('submission_unconfirmed', 503, 'Construction operation could not be confirmed.'),
            };
            $outcome = $operation === 'execute_submission' && $problem->status >= 500
                ? WireOutcome::Unknown : WireOutcome::NotApplied;
            $result = $this->wire->failure($problem, $call->traceparent, $outcome);
        }

        $response = $this->wire->response($call, $result);
        return new Response($response->body, $response->status, $response->headers);
    }
}
