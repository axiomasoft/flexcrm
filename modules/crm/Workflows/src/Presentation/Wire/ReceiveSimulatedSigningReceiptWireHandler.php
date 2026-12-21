<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Presentation\Wire;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Workflows\Application\Actions\ReceiveSimulatedSigningReceiptAction;
use FlexCrm\Modules\Workflows\Infrastructure\Wire\SigningWireAdmission;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Handles `POST /internal/v1/processes/signing/simulator/receipts` from the dedicated simulator principal.
 */
final readonly class ReceiveSimulatedSigningReceiptWireHandler
{
    public function __construct(
        private ScopedDatabasePort $db,
        private WireProtocol $wire,
        private ReceiveSimulatedSigningReceiptAction $action,
    ) {}

    #[\NoDiscard]
    public function __invoke(Request $request): Response
    {
        $call = $request->attributes->get(WireCall::class);
        if (!$call instanceof WireCall || $call->operation->name !== SigningWireAdmission::SIMULATOR_RECEIPT_OPERATION) {
            return new Response('', 403, ['Cache-Control' => 'no-store']);
        }

        try {
            if ($call->context->issuerCell !== SigningWireAdmission::SIMULATOR_PRINCIPAL
                || $call->context->audienceCell !== 'crm') {
                throw new WireError('signing_scope_denied', 403, 'Only the configured signing simulator principal may deliver simulator receipts.');
            }

            $companyId = $call->context->scopeId;
            if (!is_string($companyId) || $companyId === '') {
                throw new WireError('signing_scope_denied', 403, 'Missing scoped company context.');
            }

            $payload = (array) $call->payload();

            $recorded = $this->db->run(function () use ($companyId, $payload, $call): array {
                if ($call->deadline->remainingMs() < 1) {
                    throw new WireError('deadline_exceeded', 504, 'Simulator receipt processing deadline exceeded.', true);
                }

                return $this->action->handle($this->db->connection(), $companyId, $payload);
            });

            $result = WireResult::applied((object) $recorded, 202);
        } catch (Throwable $e) {
            $error = match (true) {
                $e instanceof WireError => $e,
                $e instanceof DomainProblem => new WireError($e->errorCode, $e->httpStatus(), $e->getMessage()),
                default => new WireError('signing_simulator_unavailable', 503, 'Signing simulator receipt handler unavailable.', true),
            };
            $result = $this->wire->failure($error, $call->traceparent);
        }

        $reply = $this->wire->response($call, $result);

        return new Response($reply->body, $reply->status, $reply->headers + ['Cache-Control' => 'no-store']);
    }
}
