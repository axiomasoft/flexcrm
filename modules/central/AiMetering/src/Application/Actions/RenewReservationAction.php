<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Services\MeteringReservation;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringResult;
use InvalidArgumentException;
use stdClass;

final readonly class RenewReservationAction
{
    public function __construct(private MeteringLedger $ledger, private MeteringReservation $reservation, private CreditReservations $credits) {}

    public function execute(MeteringRequest $request): MeteringResult
    {
        if ($request->idempotencyKey === null) {
            throw new InvalidArgumentException('Renewal requires a Wire idempotency key.');
        }
        $scope = $request->scope;
        $attempt = $request->attempt();
        $id = $request->reservation();
        $lease = $request->lease();
        $intent = $this->ledger->transaction($scope, $attempt, $request->deadline, function () use ($request, $id, $lease): stdClass|MeteringResult {
            $record = $this->reservation->require($request);
            if ($this->ledger->intent($record, 'renew', $request) !== null) {
                return $this->ledger->prepare($record, $request, 'renew');
            }

            $hold = $this->credits->current($id);
            $previous = new DateTimeImmutable($hold->lease_until);
            $eligible = $record->state === 'reserved' && $hold->state === 'held'
                && $this->ledger->intent($record, 'dispatch')?->state !== 'pending'
                && $lease <= new DateTimeImmutable($this->reservation->plan($record)['valid_until']);
            $observed = [
                'dispatch_fence' => $hold->fence, 'state_version' => $hold->state_version,
                'lease_until' => $previous->format(DATE_RFC3339_EXTENDED),
            ];
            $intent = $this->ledger->prepare($record, $request, 'renew', $observed);
            if ($eligible && $previous < $lease) {
                return $intent;
            }

            $accepted = $eligible && $previous == $lease;
            $result = ['accepted' => $accepted, 'reservation_id' => $id] + $observed;
            $this->ledger->finish($intent, $result, $accepted);

            return new MeteringResult($result);
        });
        if ($intent instanceof MeteringResult) {
            return $intent;
        }
        if ($intent->state !== 'pending') {
            return $this->replay($intent);
        }

        $request->deadline->statementTimeoutMs();
        $renewed = $this->credits->renew($scope, $id, $intent->request['state_version'], $intent->request['dispatch_fence'],
            $lease, $intent->external_effect_key);

        return $this->ledger->transaction($scope, $attempt, $request->deadline, function () use ($request, $id, $renewed): MeteringResult {
            $record = $this->reservation->require($request);
            $intent = $this->ledger->prepare($record, $request, 'renew');
            if ($intent->state !== 'pending') {
                return $this->replay($intent);
            }
            $result = ['accepted' => $renewed !== null, 'reservation_id' => $id] + ($renewed ?? $intent->request);
            $this->ledger->finish($intent, $result, $renewed !== null);

            return new MeteringResult($result);
        });
    }

    private function replay(stdClass $intent): MeteringResult
    {
        return new MeteringResult($intent->result ?? throw AiMeteringProblems::unavailable(), replayed: true);
    }
}
