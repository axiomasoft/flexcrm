<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering;

use Closure;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\AgentRuntime\Contracts\AiMeteringGateway;
use InvalidArgumentException;
use Throwable;

final readonly class ControLlmWireMeteringAdapter implements AiMeteringGateway
{
    public function __construct(
        private MeteringWireGateway $wire,
        private DispatchGuardStore $guards,
        private ReceiptStorage $receipts,
    ) {}

    public function preview(array|WireContext $context, array $bounds): array
    {
        $context = $this->context($context);
        $key = hash('sha256', json_encode($bounds, JSON_THROW_ON_ERROR));
        return $this->request($context, 'budget-preview', $key, $bounds);
    }

    public function reserve(array|WireContext $context, string $attemptKey, array $bounds): array
    {
        return $this->request($this->context($context), 'reserve-v2', $attemptKey, ['attempt_key' => $attemptKey] + $bounds);
    }

    private function context(array|WireContext $context): WireContext
    {
        return $context instanceof WireContext ? $context
            : WireContext::fromClaims($context, new WireHeaderConfig('FlexCrm', 'ai', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'));
    }

    private function request(WireContext $context, string $operation, string $key, array $payload): array
    {
        $response = $this->wire->call($context, $operation, $key, $payload)->result;
        if ($response->outcome !== WireOutcome::Applied || $response->data === null) {
            $reason = $response->problem->error_code ?? 'billing_unavailable';
            throw new DispatchOutcome($reason, $response->status);
        }
        return get_object_vars($response->data);
    }

    public function dispatch(array|WireContext $context, string $runId, array $reservation, Closure $provider): array
    {
        $context = $this->context($context);
        $binding = $this->binding($reservation);
        $attempt = $binding['attempt_key'];
        $id = $binding['reservation_id'];
        $this->receipts->assertOutsideTransaction();
        $this->guards->prepare($context, $runId, $reservation['metering_record_id'], $id, $attempt);
        $authorization = $this->wire->call($context, 'authorize-dispatch', $this->key($binding, 'dispatch'), $binding);
        $data = $authorization->result->data;
        if ($authorization->result->outcome !== WireOutcome::Applied
            || !is_bool($data->dispatch_authorized ?? null) || !is_bool($data->replayed ?? null)
            || ($data->reservation_id ?? null) !== $id || ($data->attempt_key ?? null) !== $attempt) {
            throw new DispatchOutcome('billing_unavailable', 503);
        }
        $result = (object) [
            'dispatchAuthorized' => $data->dispatch_authorized,
            'replayed' => $authorization->replayed || $data->replayed,
        ];

        if ($result->dispatchAuthorized !== true) {
            $this->guards->mark($context, $id, $attempt, 'denied');
            throw new DispatchOutcome('ai-credits-exhausted', 402);
        }
        $effect = $data->external_effect_key ?? null;
        $fence = $data->dispatch_fence ?? null;
        $limits = (array) ($data->limits ?? []);
        $validLimits = count($limits) === 4;
        foreach (['max_output_tokens', 'max_reasoning_tokens', 'max_audio_input_ms', 'max_audio_output_ms'] as $name) {
            $validLimits = $validLimits && is_int($limits[$name] ?? null) && $limits[$name] >= 0;
        }
        if ($result->dispatchAuthorized === true && $result->replayed === false
            && (!is_string($effect) || !preg_match('/\A[a-f0-9]{64}\z/', $effect) || !is_int($fence) || $fence < 1 || !$validLimits || $limits['max_output_tokens'] < 1)) {
            throw new DispatchOutcome('billing_unavailable', 503);
        }
        $localCasAcquired = $result->dispatchAuthorized === true && $result->replayed === false
            && $this->guards->acquire($context, $id, $attempt);
        if (!($result->dispatchAuthorized === true && $result->replayed === false && $localCasAcquired === true)) {
            $this->guards->mark($context, $id, $attempt, 'aborted_replayed');
            $status = $this->wire->call($context, 'status-v2', $this->key($binding, 'status'), $binding);
            throw new DispatchOutcome($status->result->outcome === WireOutcome::Applied ? 'aborted_replayed' : 'billing_unavailable',
                $status->result->outcome === WireOutcome::Applied ? 409 : 503);
        }

        try {
            $this->receipts->assertOutsideTransaction();
            $receipt = $provider($effect, $limits);
            return $this->settle($context, $binding + ['dispatch_fence' => $fence], $effect, $receipt);
        } catch (Throwable $failure) {
            $this->guards->mark($context, $id, $attempt, 'unknown');
            $status = $this->wire->call($context, 'status-v2', $this->key($binding, 'unknown'), $binding + [
                'report_unknown' => true, 'dispatch_fence' => $fence,
            ]);
            if ($status->result->outcome !== WireOutcome::Applied) {
                throw new DispatchOutcome('billing_unavailable', 503);
            }
            throw $failure;
        }
    }

    /** @param array<string, mixed> $reservation @return array{reservation_id: string, attempt_key: string} */
    private function binding(array $reservation): array
    {
        foreach (['reservation_id', 'attempt_key', 'metering_record_id'] as $field) {
            if (!is_string($reservation[$field] ?? null) || $reservation[$field] === '' || strlen($reservation[$field]) > 96) {
                throw new InvalidArgumentException('Incomplete metering reservation.');
            }
        }
        return ['reservation_id' => $reservation['reservation_id'], 'attempt_key' => $reservation['attempt_key']];
    }

    /** @param array<string, mixed> $binding @param array<string, mixed> $receipt @return array<string, mixed> */
    public function settle(WireContext $context, array $binding, string $effect, array $receipt): array
    {
        $physicalCall = $receipt['physical_call_id'] ?? null;
        if (!is_string($physicalCall) || $physicalCall === '') {
            throw new InvalidArgumentException('Provider receipt requires a physical call ID.');
        }
        $receipt['dispatch_fence'] = $binding['dispatch_fence'];
        $digest = $this->receipts->persist($effect, $receipt);
        $operation = ($receipt['overdraft'] ?? false) === true ? 'record-overdraft-v2' : 'capture-v2';
        $capture = $this->wire->call($context, $operation, $this->key($binding, $operation), $binding + [
            'receipt' => (object) $receipt, 'receipt_sha256' => $digest,
        ]);
        if ($capture->result->outcome !== WireOutcome::Applied
            || ($capture->result->data->reservation_id ?? null) !== $binding['reservation_id']
            || !in_array($capture->result->data->state ?? null, ['settled', 'reconciled_overdraft', 'settled_conservative'], true)) {
            throw new DispatchOutcome('settlement_unconfirmed', 503);
        }
        $this->guards->mark($context, $binding['reservation_id'], $binding['attempt_key'], 'settled', $physicalCall);
        return (array) $capture->result->data;
    }

    /** @param array<string, mixed> $binding */
    private function key(array $binding, string $operation): string
    {
        return hash('sha256', $operation."\n".$binding['reservation_id']."\n".$binding['attempt_key']);
    }
}
