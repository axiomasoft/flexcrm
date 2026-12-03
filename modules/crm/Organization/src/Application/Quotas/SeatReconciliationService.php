<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Quotas;

use FlexCrm\Modules\Organization\Application\Actions\ReconcileSeatsAction;

final readonly class SeatReconciliationService
{
    public function __construct(private ReconcileSeatsAction $action) {}

    public static function lockKey(string $account): string
    {
        return ReconcileSeatsAction::lockKey($account);
    }

    public function exchange(string $account, string $freeze, string $activate): int
    {
        return $this->action->exchange($account, $freeze, $activate);
    }
}
