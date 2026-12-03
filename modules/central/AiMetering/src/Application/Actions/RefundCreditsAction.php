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

final readonly class RefundCreditsAction
{
    public function __construct(
        private MeteringLedger $ledger,
        private MeteringReservation $reservation,
        private CreditReservations $credits,
        private CreditSettlement $settlement,
        private QuoteCredits $quotes,
    ) {}

    public function execute(MeteringRequest $request): MeteringResult
    {
        $receipt = ProviderReceipt::fromRequest($request);
        $predecessor = $request->sha256('predecessor_digest');
        $scope = $request->scope;
        $attempt = $request->attempt();
        $record = $this->reservation->require($request);
        $credits = $this->ledger->intent($record, 'refund') === null
            ? $this->quotes->value($this->reservation->plan($record), $receipt)->amount->creditsMinor : '0';

        $intent = $this->ledger->transaction($scope, $attempt, $request->deadline, function () use ($request, $receipt, $predecessor, $credits): stdClass {
            $record = $this->reservation->require($request);
            $this->reservation->assertFence($request, $record);
            if ($this->ledger->intent($record, 'refund') !== null) {
                return $this->ledger->prepare($record, $request, 'refund');
            }
            $captured = $this->ledger->intent($record, 'capture') ?? $this->ledger->intent($record, 'overdraft');
            $prior = $captured?->request['breakdown'] ?? [];
            $breakdown = [
                'physical_call_id' => $receipt->physicalCall, 'prompt_tokens' => $receipt->prompt,
                'completion_tokens' => $receipt->completion, 'reasoning_tokens' => $receipt->reasoning,
                'audio_input_ms' => $receipt->audioInput, 'audio_output_ms' => $receipt->audioOutput,
            ];
            if ($captured?->state !== 'succeeded' || ($captured->result['usage_digest'] ?? null) !== $predecessor
                || ($prior['physical_call_id'] ?? null) !== $receipt->physicalCall
                || !BigInteger::of($credits)->isLessThan($record->billable_credits_minor)) {
                throw AiMeteringProblems::conflict();
            }
            foreach (array_diff_key($breakdown, ['physical_call_id' => true]) as $field => $value) {
                if ($value > ($prior[$field] ?? -1)) {
                    throw AiMeteringProblems::conflict();
                }
            }

            // Corrections have their own intent and revision, leaving the settled record immutable.
            return $this->ledger->prepare($record, $request, 'refund', [
                'receipt_sha256' => $receipt->digest, 'predecessor_digest' => $predecessor,
                'breakdown' => $breakdown,
            ], $credits);
        });
        if ($intent->state === 'succeeded') {
            return new MeteringResult($intent->result, replayed: true);
        }

        $request->deadline->statementTimeoutMs();
        $commit = $this->settlement->prepareRefund($scope, $this->credits->current($request->reservation()), $intent);

        return $this->ledger->transaction($scope, $attempt, $request->deadline, function () use ($request, $commit): MeteringResult {
            $record = $this->reservation->require($request);
            $intent = $this->ledger->prepare($record, $request, 'refund');
            if ($intent->state === 'succeeded') {
                return new MeteringResult($intent->result, replayed: true);
            }
            $usage = $commit();
            $result = [
                'reservation_id' => $record->tariffler_reservation_id, 'state' => $record->state,
                'billable_credits_minor' => $usage['credits'], 'usage_digest' => $usage['digest'],
            ];
            $this->ledger->finish($intent, $result);

            return new MeteringResult($result);
        });
    }
}
