<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Services\SynchronizeReservation;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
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
                        ?? throw AiMeteringProblems::unavailable();
                    $this->synchronize->execute($record, $this->credits->current($candidate->tariffler_reservation_id));
                });
                $processed++;
            } catch (DomainProblem $error) {
                if ($error->errorCode !== 'ai_metering.command_in_progress' && $error->errorCode !== 'command_in_progress') {
                    throw $error;
                }
            }
        }

        return $processed;
    }
}
