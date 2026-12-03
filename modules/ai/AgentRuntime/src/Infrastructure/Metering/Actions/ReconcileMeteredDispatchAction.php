<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\Actions;

use Closure;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\ControLlmWireMeteringAdapter;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\DispatchGuardStore;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\DispatchOutcome;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\MeteringWireGateway;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\ReceiptStorage;

final readonly class ReconcileMeteredDispatchAction
{
    public function __construct(private MeteringWireGateway $wire, private ControLlmWireMeteringAdapter $metering,
        private DispatchGuardStore $guards, private ReceiptStorage $receipts) {}

    /**
     * The lookup only queries the provider by its existing operation key.
     * Null retains an unknown outcome. No-effect evidence must come from a definitive provider answer.
     *
     * @param Closure(string): (?array<string, mixed>) $lookup
     * @return array<string, mixed>|null
     */
    public function execute(WireContext $context, string $reservation, string $attempt, Closure $lookup): ?array
    {
        $binding = ['reservation_id' => $reservation, 'attempt_key' => $attempt];
        $key = hash('sha256', $reservation."\n".$attempt);
        $this->receipts->assertOutsideTransaction();
        $result = $this->wire->call($context, 'status-v2', $key, $binding)->result;
        $status = $result->data;
        if ($result->outcome !== WireOutcome::Applied || ($status->attempt_key ?? null) !== $attempt
            || ($status->reservation_id ?? null) !== $reservation) {
            throw new DispatchOutcome('billing_unavailable', 503);
        }
        if (in_array($status->state, ['settled', 'settled_conservative', 'reconciled_overdraft', 'released'], true)) {
            $this->guards->mark($context, $reservation, $attempt, 'settled');
            return get_object_vars($status);
        }
        if (!in_array($status->state, ['unknown', 'abandoned_unknown', 'settle_pending', 'overdraft_pending'], true)) {
            return null;
        }
        $effect = $status->external_effect_key ?? null;
        $fence = $status->dispatch_fence ?? null;
        if (!is_string($effect) || !preg_match('/\A[a-f0-9]{64}\z/', $effect) || !is_int($fence) || $fence < 1) {
            throw new DispatchOutcome('invalid_dispatch_status', 503);
        }
        $verified = $lookup($effect);
        if ($verified === null) {
            return null;
        }
        if (isset($verified['physical_call_id'])) {
            return $this->metering->settle($context, $binding + ['dispatch_fence' => $fence], $effect, $verified);
        }
        if (!is_string($verified['no_effect_evidence'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $verified['no_effect_evidence'])) {
            throw new DispatchOutcome('invalid_provider_evidence', 503);
        }
        $release = $this->wire->call($context, 'release-v2', hash('sha256', 'release:'.$key), $binding + [
            'no_effect_evidence' => $verified['no_effect_evidence'], 'dispatch_fence' => $fence,
        ])->result;
        if ($release->outcome !== WireOutcome::Applied || ($release->data->state ?? null) !== 'released') {
            throw new DispatchOutcome('release_unconfirmed', 503);
        }
        $this->guards->mark($context, $reservation, $attempt, 'settled');
        return get_object_vars($release->data);
    }
}
