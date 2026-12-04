<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma;

use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\ExternalEgress\Application\DeliverWebhookHandler;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Redis\RedisManager;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class WebhookProxymaWireEndpoint
{
    public const PATH = '/internal/v1/proxyma/deliver-webhook';
    public const OPERATION = 'ai.proxyma.deliver_webhook';
    public const ISSUER = 'feed';

    public function __construct(private WireProtocol $wire, private DeliverWebhookHandler $deliver,
        private DatabaseManager $connections, private RedisManager $redis) {}

    public function __invoke(Request $request): Response
    {
        try {
            foreach ($this->connections->getConnections() as $connection) {
                if ($connection->transactionLevel() !== 0 || $connection->getRawPdo() instanceof \PDO
                    && $connection->getRawPdo()->inTransaction()) {
                    throw new WireError('wire_inside_transaction', 503, 'Webhook delivery requires Tx0.', true);
                }
            }
            if (strlen($request->getContent()) > 360_448) {
                throw new WireError('payload_too_large', 413, 'Webhook request exceeds its size limit.');
            }
            $call = $this->wire->verifyRequest(
                new WireRequest($request->method(), $request->getPathInfo(), $request->headers->all(), $request->getContent()),
                new WireOperation(self::OPERATION, 'POST', self::PATH),
            );
        } catch (WireError $error) {
            $response = $this->wire->badRequest($error);
            return new Response($response->body, $response->status, $response->headers);
        }

        try {
            if ($call->context->issuerCell !== self::ISSUER || $call->context->scopeMode !== ScopeMode::Scoped
                || $call->context->scopeId === null || (string) config('proxyma.policy.project_defaults.tenant_account_id') !== $call->context->accountId
                || (string) config('proxyma.policy.project_defaults.tenant_incarnation') !== $call->context->incarnation) {
                throw new WireError('forbidden_issuer', 403, 'Webhook delivery requires the Feed identity, a company scope and the deployed tenant binding.');
            }
            if (!$this->redis->connection()->set('proxyma:webhook:nonce:'.$call->context->nonce, '1', 'EX', 65, 'NX')) {
                throw new WireError('wire_replay_detected', 409, 'The Wire nonce was already used.');
            }
            $request->attributes->set(WireCall::class, $call);
            $result = $this->deliver->execute($call->payload(), $call->traceparent);
            $wireResult = WireResult::applied((object) $result);
            if ($result['replayed'] === true) {
                $wireResult = $wireResult->asReplay();
            }
        } catch (Throwable $failure) {
            $problem = match (true) {
                $failure instanceof WireError => $failure,
                $failure instanceof InvalidArgumentException => new WireError('destination_forbidden', 422, 'Webhook destination is forbidden.'),
                default => new WireError('webhook_delivery_unknown', 503, 'Webhook delivery could not be confirmed.', true),
            };
            $wireResult = $this->wire->failure($problem, $call->traceparent,
                $problem->status >= 500 ? WireOutcome::Unknown : WireOutcome::NotApplied);
        } finally {
            $request->attributes->remove(WireCall::class);
            $request->attributes->remove('proxyma.webhook.pinned_ip');
        }

        $response = $this->wire->response($call, $wireResult);
        return new Response($response->body, $response->status, $response->headers);
    }
}
