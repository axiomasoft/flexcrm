<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Wakeups\Services;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DynamicProcesses\Application\Projection\Ports\ProjectionRepository;
use FlexCrm\Modules\DynamicProcesses\Domain\Schema\CustomFieldValidator;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;

final readonly class IndexBackfillHandler implements WakeupHandlerInterface
{
    public function __construct(private ProjectionRepository $repository, private IndexBackfillSchedule $schedule) {}

    public function type(): WakeupTypeRegistry
    {
        return WakeupTypeRegistry::IndexBackfill;
    }

    public function handle(ConnectionInterface $db, ScopeContext $scope, WakeupContext $lease): WakeupOutcome
    {
        $company = $lease->companyId;
        $id = $lease->wakeup->entityId;
        $payload = $lease->wakeup->payload;
        $generation = $payload->generation ?? null;
        $after = $payload->after ?? null;
        if ($scope->scopeId !== $company || $lease->wakeup->entityType !== 'proc.field'
            || !CustomFieldValidator::uuid($generation) || ($after !== null && !CustomFieldValidator::uuid($after))) {
            return WakeupOutcome::DeadLetter;
        }
        $field = $this->repository->field($db, $company, $id);
        if ($field === null) {
            return WakeupOutcome::Obsolete;
        }
        $this->repository->lockSchema($db, $field->schema_id, true);
        $field = $this->repository->field($db, $company, $id);
        if ($field === null || $field->index_generation !== $generation || !in_array($field->index_state, ['backfilling', 'dropping'], true)) {
            return WakeupOutcome::Obsolete;
        }
        $next = $this->repository->backfillChunk($db, $company, $field, $after);
        if ($next === null) {
            $this->repository->changeIndex($db, $company, $id, ['index_state' => $field->index_state === 'backfilling' ? 'ready' : 'none']);
        } else {
            $this->schedule->schedule($db, $company, $id, $generation, $next);
        }

        return WakeupOutcome::Done;
    }
}
