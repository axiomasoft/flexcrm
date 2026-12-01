<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Services\SynchronizeReservation;
use FlexCrm\Modules\AiMetering\Domain\MeteringProblem;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;

final readonly class SweepReservationsAction
{
    public function __construct(
        private MeteringLedger $ledger,
        private CreditReservations $credits,
        private SynchronizeReservation $synchronize,
    ) {}

    public function execute(int $limit = 100): int
    {
        $processed = 0;
        foreach ($this->ledger->expired($limit) as $candidate) {
            $scope = new MeteringScope($candidate->account_id, $candidate->company_id, $candidate->incarnation);
            try {
                $this->credits->expire($this->credits->current($candidate->tariffler_reservation_id));
                $this->ledger->transaction($scope, $candidate->attempt_key, null, function () use ($scope, $candidate): void {
                    $record = $this->ledger->record($scope, $candidate->attempt_key, $candidate->tariffler_reservation_id)
                        ?? throw MeteringProblem::unavailable();
                    $this->synchronize->execute($record, $this->credits->current($candidate->tariffler_reservation_id));
                });
                $processed++;
            } catch (MeteringProblem $error) {
                if ($error->errorCode !== 'command_in_progress') {
                    throw $error;
                }
            }
        }

        return $processed;
    }
}
