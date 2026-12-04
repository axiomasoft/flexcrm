<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use Brick\Math\BigInteger;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditSettlement;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexCrm\Modules\AiMetering\Application\Services\QuoteCredits;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringResult;
use FlexCrm\Modules\AiMetering\Domain\ProviderReceipt;
use stdClass;

final readonly class SettleCreditsAction
{
    public function __construct(
        private MeteringLedger $ledger,
        private MeteringReservation $reservation,
        private CreditReservations $credits,
        private CreditSettlement $settlement,
        private QuoteCredits $quotes,
    ) {}

    public function execute(MeteringRequest $request, bool $overdraft): MeteringResult
    {
        $receipt = ProviderReceipt::fromRequest($request);
        if ($receipt->overdraft !== $overdraft) {
            throw AiMeteringProblems::conflict();
        }
        $scope = $request->scope;
        $attempt = $request->attempt();
        $record = $this->reservation->require($request);
        $this->reservation->assertFence($request, $record);
        $kind = $overdraft ? 'overdraft' : 'capture';
        $pending = $overdraft ? 'overdraft_pending' : 'settle_pending';
        $hold = $this->credits->current($request->reservation());
        $plan = $this->reservation->plan($record);
        $measurement = $this->ledger->intent($record, $kind) === null ? $this->measure($receipt, $plan) : [];
        $intent = $this->ledger->transaction($scope, $attempt, $request->deadline, function () use (
            $request, $receipt, $hold, $kind, $pending, $measurement, $overdraft,
        ): stdClass {
            $record = $this->reservation->require($request);
            $this->reservation->assertFence($request, $record);
            if ($this->ledger->intent($record, $kind) !== null) {
                return $this->ledger->prepare($record, $request, $kind);
            }
            if (!in_array($record->state, ['dispatching', 'unknown', 'abandoned_unknown'], true)
                || !in_array($hold->state, ['dispatching', 'pending_reconciliation'], true)
                || $this->ledger->intent($record, $overdraft ? 'capture' : 'overdraft') !== null) {
                throw AiMeteringProblems::conflict();
            }
            if ($overdraft) {
                if ($this->ledger->policy($request->scope)->overdraft_enabled !== true) {
                    throw AiMeteringProblems::exhausted();
                }
                $this->settlement->assertOverdraftEligible($request->scope, $hold);
            }
            $this->ledger->pinReceipt($record, $receipt);
            $this->ledger->update($record, $pending, [
                'pinned_receipt_sha256' => $receipt->digest,
                'prompt_tokens' => $receipt->prompt, 'completion_tokens' => $receipt->completion,
                'reasoning_tokens' => $receipt->reasoning, 'cogs_usd' => $measurement['cogs'],
            ]);

            return $this->ledger->prepare($record, $request, $kind, [
                'receipt_sha256' => $receipt->digest, 'conservative' => $measurement['conservative'],
                'breakdown' => [
                    'prompt_tokens' => $receipt->prompt, 'completion_tokens' => $receipt->completion,
                    'reasoning_tokens' => $receipt->reasoning, 'audio_input_ms' => $receipt->audioInput,
                    'audio_output_ms' => $receipt->audioOutput, 'physical_call_id' => $receipt->physicalCall,
                ],
            ], $measurement['credits']);
        });
        if ($intent->state === 'succeeded') {
            return new MeteringResult($intent->result, replayed: true);
        }

        $request->deadline->statementTimeoutMs();
        $commit = $this->settlement->prepareCapture($scope, $hold, $intent, $overdraft);

        return $this->ledger->transaction($scope, $attempt, $request->deadline, function () use ($request, $kind, $pending, $commit, $overdraft): MeteringResult {
            $record = $this->reservation->require($request);
            $intent = $this->ledger->prepare($record, $request, $kind);
            if ($intent->state === 'succeeded') {
                return new MeteringResult($intent->result, replayed: true);
            }
            if ($record->state !== $pending) {
                throw AiMeteringProblems::conflict();
            }
            $usage = $commit();
            $state = $intent->request['conservative'] ? 'settled_conservative' : ($overdraft ? 'reconciled_overdraft' : 'settled');
            $this->ledger->update($record, $state, ['billable_credits_minor' => $usage['credits']]);
            $plan = $this->reservation->plan($record);
            if (($plan['monthly_credit_cap'] ?? null) !== null) {
                $this->ledger->publishCreditThresholds($record, $plan['route_id'], $plan['monthly_credit_cap'], $usage['credits']);
            }
            $result = [
                'reservation_id' => $record->tariffler_reservation_id, 'state' => $state,
                'billable_credits_minor' => $usage['credits'], 'usage_digest' => $usage['digest'],
            ];
            $this->ledger->finish($intent, $result);

            return new MeteringResult($result);
        });
    }

    /**
     * @param array<string, mixed> $plan
     * @return array{credits: string, conservative: bool, cogs: string}
     */
    private function measure(ProviderReceipt $receipt, array $plan): array
    {
        $valuation = $this->quotes->value($plan, $receipt);
        $actual = $valuation->amount;
        $held = $plan['wire']['reserved_credits_minor'];
        $overrun = BigInteger::of($actual->creditsMinor)->isGreaterThan($held)
            || $receipt->prompt > $plan['prompt_tokens']
            || $receipt->completion > $plan['wire']['clamped_max_output_tokens']
            || $receipt->reasoning > $plan['wire']['clamped_max_reasoning_tokens']
            || $receipt->audioInput > $plan['wire']['max_audio_input_ms']
            || $receipt->audioOutput > $plan['wire']['max_audio_output_ms'];

        return ['credits' => (string) BigInteger::min($held, $actual->creditsMinor),
            'cogs' => $valuation->providerCostMicros, 'conservative' => $overrun];
    }
}
