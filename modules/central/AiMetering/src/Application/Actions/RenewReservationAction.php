<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringResult;

final readonly class RenewReservationAction
{
    public function __construct(private MeteringLedger $ledger, private MeteringReservation $reservation, private CreditReservations $credits) {}

    public function execute(MeteringRequest $request): MeteringResult
    {
        $record = $this->reservation->require($request);
        $id = $request->reservation();
        $lease = $request->lease();
        $hold = $this->credits->current($id);
        $eligible = $record->state === 'reserved' && $hold->state === 'held'
            && $this->ledger->intent($record, 'dispatch')?->state !== 'pending'
            && $lease <= new DateTimeImmutable($this->reservation->plan($record)['valid_until']);
        $previous = new DateTimeImmutable($hold->lease_until);
        $replayed = $eligible && $previous == $lease;
        $accepted = $replayed;
        if ($eligible && $previous < $lease) {
            $request->deadline->statementTimeoutMs();
            $key = $request->scope->effectKey($request->attempt(), 'renew:'.$request->digest.':'.$hold->fence);
            $accepted = $this->credits->renew($request->scope, $hold, $lease, $key);
            $hold = $this->credits->current($id);
        }

        return new MeteringResult([
            'accepted' => $accepted, 'reservation_id' => $id, 'dispatch_fence' => $hold->fence,
            'state_version' => $hold->state_version, 'lease_until' => (new DateTimeImmutable($hold->lease_until))->format(DATE_RFC3339_EXTENDED),
        ], $replayed);
    }
}
