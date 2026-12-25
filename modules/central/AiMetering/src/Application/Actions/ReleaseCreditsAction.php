<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringResult;
use stdClass;

final readonly class ReleaseCreditsAction
{
    public function __construct(private MeteringLedger $ledger, private MeteringReservation $reservation, private CreditReservations $credits) {}

    public function execute(MeteringRequest $request): MeteringResult
    {
        $scope = $request->scope;
        $attempt = $request->attempt();
        $evidence = array_key_exists('no_effect_evidence', $request->input) ? $request->sha256('no_effect_evidence') : null;
        $intent = $this->ledger->transaction($scope, $attempt, $request->deadline, function () use ($request, $evidence): stdClass|MeteringResult {
            $record = $this->reservation->require($request);
            if ($this->ledger->intent($record, 'release') !== null) {
                return $this->ledger->prepare($record, $request, 'release');
            }
            if ($evidence !== null || array_key_exists('dispatch_fence', $request->input)) {
                $this->reservation->assertFence($request, $record);
            }
            if ($record->state === 'released') {
                return new MeteringResult($this->released($record), replayed: true);
            }
            if ($evidence === null) {
                if ($record->state !== 'reserved' || in_array($this->ledger->intent($record, 'dispatch')?->state, ['pending', 'succeeded'], true)) {
                    throw AiMeteringProblems::conflict();
                }
            } else {
                if (!in_array($record->state, ['unknown', 'abandoned_unknown'], true) || $record->pinned_receipt_sha256 !== null) {
                    throw AiMeteringProblems::conflict();
                }
            }
            $this->ledger->update($record, 'release_pending');

            return $this->ledger->prepare($record, $request, 'release', ['evidence' => $evidence]);
        });
        if ($intent instanceof MeteringResult) {
            return $intent;
        }
        if ($intent->state === 'succeeded') {
            return new MeteringResult($intent->result, replayed: true);
        }

        $hold = $this->credits->current($request->reservation());
        $release = null;
        if (!in_array($hold->state, ['released', 'expired'], true)) {
            $request->deadline->statementTimeoutMs();
            $key = hash('sha256', $intent->external_effect_key.':'.$hold->fence);
            $release = $this->credits->prepareRelease($scope, $hold, $key, $evidence);
        }

        return $this->ledger->transaction($scope, $attempt, $request->deadline, function () use ($request, $release): MeteringResult {
            $record = $this->reservation->require($request);
            $intent = $this->ledger->prepare($record, $request, 'release');
            if ($intent->state === 'succeeded') {
                return new MeteringResult($intent->result, replayed: true);
            }
            if (!in_array($record->state, ['release_pending', 'released'], true)) {
                throw AiMeteringProblems::conflict();
            }
            if ($release !== null && !$release()) {
                throw AiMeteringProblems::unavailable();
            }
            if ($record->state === 'release_pending') {
                $this->ledger->update($record, 'released');
            }
            $result = $this->released($record);
            $this->ledger->finish($intent, $result);

            return new MeteringResult($result);
        });
    }

    /** @return array{reservation_id: string, state: string} */
    private function released(stdClass $record): array
    {
        return ['reservation_id' => $record->tariffler_reservation_id, 'state' => 'released'];
    }
}
