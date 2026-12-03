<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Wakeups\Ports;

use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;

interface CrmWakeupRepository
{
    public function ensureTimelineHorizon(ConnectionInterface $db): void;

    public function markRequestSla(ConnectionInterface $db, string $company, string $request): void;

    public function checkRotten(ConnectionInterface $db, string $company, string $deal, DateTimeImmutable $dueAt, ?string $anchorAt, ?string $stageId): void;

    public function reconcileQuotas(ConnectionInterface $db, string $company): void;
}
