<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Wakeups\Services;

use FlexCrm\Modules\Crm\Application\Analytics\Ports\AnalyticsRepository;
use FlexCrm\Modules\Crm\Application\Health\Ports\AccountHealthRepository;
use FlexCrm\Modules\Crm\Application\Wakeups\Actions\SweepRelationsAction;
use FlexCrm\Modules\Crm\Application\Wakeups\Ports\CrmWakeupRepository;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;

final readonly class CrmWakeupHandlerFactory
{
    public function __construct(
        private CrmWakeupRepository $crm,
        private AnalyticsRepository $analytics,
        private SweepRelationsAction $relations,
        private AccountHealthRepository $health,
    ) {}

    public function make(WakeupTypeRegistry $type): CrmWakeupHandler
    {
        return new CrmWakeupHandler($type, $this->crm, $this->analytics, $this->relations, $this->health);
    }
}
