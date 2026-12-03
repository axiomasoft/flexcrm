<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Wire;

use Closure;
use FlexChassis\Outbox\Contracts\RemoteCustodyRequest;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\Organization\Application\Ports\IdentityWireGatewayPort;
use stdClass;
use Throwable;

final readonly class ControlPlaneIdentityWireClient implements IdentityWireGatewayPort, RemoteCustodyTransportInterface
{
    private const array DESTINATIONS = [
        'cp.identity.issue_invitation' => ['identity/issue-invitation', true],
        'cp.identity.revoke_membership' => ['identity/revoke-membership', true],
        'cp.identity.list_tokens' => ['identity/list-tokens', false],
        'cp.identity.issue_token' => ['identity/issue-token', true],
        'cp.identity.revoke_token' => ['identity/revoke-token', true],
        'cp.quotas.acquire_capacity' => ['quotas/acquire-capacity', true],
        'cp.quotas.acquire_seat' => ['quotas/acquire-seat', true],
        'cp.quotas.release_capacity' => ['quotas/release-capacity', true],
        'cp.quotas.release_seat' => ['quotas/release-seat', true],
    ];

    public function __construct(private WireClient $wire, private WireHeaderConfig $headers) {}

    public function refuseInsideTransaction(): void
    {
        $this->wire->refuseInsideTransaction();
    }

    public function issueInvitation(array $claims, string $operationId, array $input): array
    {
        return $this->invoke('cp.identity.issue_invitation', $claims, $operationId, $input, $operationId);
    }

    public function invoke(
        string $operation, array $claims, string $operationId, array $input, ?string $key = null, ?WireDeadlineBudget $budget = null,
    ): array {
        $receipt = $this->send($operation, $claims, $operationId, $input, $key, null, $budget);
        $result = $receipt->result;
        if ($result->outcome === WireOutcome::Applied && $result->data instanceof stdClass) {
            return json_decode(json_encode($result->data, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        }
        $error = $result->problem->error_code ?? null;
        if ($result->outcome === WireOutcome::NotApplied && is_string($error)
            && preg_match('/\A[a-z][a-z0-9_]{1,95}\z/', $error) === 1 && $result->status < 500) {
            if (in_array($error, ['idempotency_payload_mismatch', 'idempotency_scope_mismatch'], true)) {
                $error = 'idempotency_key_conflict';
            }
            throw new WireError($error, $result->status, 'Control Plane rejected the request.', $error === 'command_in_progress');
        }

        throw new WireError('control_plane_unavailable', 503, 'Control Plane could not confirm the request.', true);
    }

    public function dispatch(RemoteCustodyRequest $request): WireReceipt
    {
        $this->refuseInsideTransaction();
        $payload = json_decode($request->canonicalPayloadJson, true, 512, JSON_THROW_ON_ERROR);
        $claims = $payload['context'] ?? null;
        $data = $payload['input'] ?? null;
        if (!is_array($claims) || !is_array($data) || $request->accountId !== ($claims['account_id'] ?? null)
            || $request->scopeId !== ($claims['company_id'] ?? null)) {
            throw new WireError('invalid_intent_scope', 403, 'The saved intent has an invalid tenant scope.');
        }

        return $this->send($request->intentKind, $claims, $request->operationId, $data, $request->operationId, $request->traceparent);
    }

    public function context(array $claims): WireContext
    {
        return WireContext::fromClaims($claims, $this->headers, accountLevel: true);
    }

    /** @param (Closure(): int)|null $remainingMs */
    public function quotaCommand(string $kind, array $claims, string $operationId, array $input, ?Closure $remainingMs): array
    {
        $budget = $remainingMs === null ? null : WireDeadlineBudget::start($remainingMs());
        $result = $this->send($kind, $claims, $operationId, $input, $operationId, null, $budget)->result;

        return [
            'outcome' => $result->outcome->value, 'status' => $result->status,
            'replayed' => $result->replayed, 'error_code' => $result->problem->error_code ?? null,
            'data' => (array) $result->data,
        ];
    }

    public function dispatchIntentHint(array $intent, ?string $traceparent = null): bool
    {
        try {
            $receipt = $this->dispatch(new RemoteCustodyRequest(
                $intent['account_id'], $intent['scope_id'], $intent['intent_kind'], $intent['idempotency_key'],
                $intent['operation_id'], $intent['input_digest'], $intent['canonical_payload_json'], $traceparent,
            ));

            return $receipt->result->outcome === WireOutcome::Applied;
        } catch (Throwable $error) {
            report($error);

            return false;
        }
    }

    private function send(
        string $operation, array $claims, string $operationId, array $input, ?string $key, ?string $trace, ?WireDeadlineBudget $budget = null,
    ): WireReceipt {
        $this->refuseInsideTransaction();
        [$slug, $mutation] = self::DESTINATIONS[$operation] ?? throw new \InvalidArgumentException('Unknown Control Plane operation.');
        $context = $this->context($claims);

        return $this->wire->call(
            new WireOperation($operation, 'POST', '/internal/v1/'.$slug, $mutation, accountLevel: true),
            $context,
            $operationId,
            $key,
            json_encode(['account_id' => $context->accountId] + $input, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            $trace, budget: $budget,
        );
    }
}
