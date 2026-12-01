<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexCrm\Modules\AiMetering\Application\Services\SynchronizeReservation;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringResult;
use InvalidArgumentException;

final readonly class ReservationStatusAction
{
    public function __construct(
        private MeteringLedger $ledger,
        private MeteringReservation $reservation,
        private CreditReservations $credits,
        private SynchronizeReservation $synchronize,
    ) {}

    public function execute(MeteringRequest $request): MeteringResult
    {
        $report = array_key_exists('report_unknown', $request->input) ? $request->input['report_unknown'] : false;
        if (!is_bool($report)) {
            throw new InvalidArgumentException('Invalid unknown status report.');
        }

        return $this->ledger->transaction($request->scope, $request->attempt(), $request->deadline, function () use ($request, $report): MeteringResult {
            $record = $this->reservation->require($request);
            if ($report || array_key_exists('dispatch_fence', $request->input)) {
                $this->reservation->assertFence($request, $record);
            }
            $hold = $this->credits->current($request->reservation());
            $record = $this->synchronize->execute($record, $hold, $report);

            return new MeteringResult(MeteringReservation::binding($record) + [
                'state' => $record->state,
                'dispatch_fence' => (int) $record->dispatch_fence,
                'external_effect_key' => $this->ledger->intent($record, 'dispatch')?->external_effect_key,
                'reservation_state' => $hold->state,
                'state_version' => $hold->state_version,
                'lease_until' => (new DateTimeImmutable($hold->lease_until))->format(DATE_RFC3339_EXTENDED),
            ]);
        });
    }
}
