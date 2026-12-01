<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Services;

use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use stdClass;

final readonly class SynchronizeReservation
{
    public function __construct(private MeteringLedger $ledger) {}

    public function execute(stdClass $record, stdClass $hold, bool $reportedUnknown = false): stdClass
    {
        if ($record->state === 'reserved' && $hold->state === 'expired') {
            $this->advance($record, 'release_pending');
        }
        if ($record->state === 'release_pending' && in_array($hold->state, ['released', 'expired'], true)) {
            $this->advance($record, 'released');
        }

        if ($hold->state === 'pending_reconciliation' && $record->state === 'reserved') {
            $intent = $this->ledger->intent($record, 'dispatch');
            if ($intent !== null && $hold->dispatch_attempt === MeteringReservation::dispatchAttempt($record->attempt_key)) {
                $fence = $intent->request['fence'] + 1;
                $this->ledger->update($record, 'dispatching', ['dispatch_fence' => $fence]);
                $record->state = 'dispatching';
                $record->dispatch_fence = $fence;
            }
        }

        if ($record->state === 'dispatching' && ($reportedUnknown || $hold->state === 'pending_reconciliation')) {
            $this->advance($record, 'unknown');
        }

        return $record;
    }

    private function advance(stdClass $record, string $state): void
    {
        $this->ledger->update($record, $state);
        $record->state = $state;
    }
}
