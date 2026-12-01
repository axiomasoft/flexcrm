<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Wakeups;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Tasks\Application\Recurrence\Actions\MaterializeRecurrenceAction;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceWakeupScheduler;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;

final readonly class RecurrenceMaterializeWakeupHandler implements WakeupHandlerInterface
{
    public function __construct(private MaterializeRecurrenceAction $materialize) {}

    public function type(): WakeupTypeRegistry
    {
        return WakeupTypeRegistry::RecurrenceMaterialize;
    }

    public function handle(ConnectionInterface $db, ScopeContext $scope, WakeupContext $lease): WakeupOutcome
    {
        $wakeup = $lease->wakeup;
        $version = $wakeup->payload->rule_version ?? null;
        if ($wakeup->entityType !== RecurrenceWakeupScheduler::ENTITY || !is_int($version) || $version < 1) {
            return WakeupOutcome::Obsolete;
        }

        return $this->materialize->execute($db, $scope, $wakeup->entityId, $version, new DateTimeImmutable());
    }
}
