<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Services;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessEvents;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessRepository;
use FlexCrm\Modules\DynamicProcesses\Domain\SmartProcess\SmartProcessProblem;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class StageTransitioner
{
    public function __construct(
        private SmartProcessAccess $access,
        private SmartProcessRecords $records,
        private SmartProcessRepository $store,
        private SmartProcessEvents $events,
        private StageWorkflow $workflow,
        private StateMachineSqlGuard $guard,
    ) {}

    public function move(string $slug, string $id, string $stageId, int $version): array
    {
        [$entity, $snapshot, $stages] = $this->records->snapshot($slug, $id, 'move_stage', $stageId);
        $auth = $this->records->authorize($slug, 'move_stage', $entity, $snapshot, ['stage_id' => $stageId], $stageId);
        $definition = ($stages[$stageId] ?? throw new SmartProcessProblem('sp_invalid_stage'))->on_enter_proc_def_id;
        $prepared = $definition === null ? null : $this->workflow->prepare($auth, $definition, $snapshot->department_id);

        return $this->access->run($auth, function (ConnectionInterface $db) use ($auth, $slug, $entity, $snapshot, $stageId, $definition, $prepared, $version): array {
            [$entity, $record] = $this->records->current($db, $auth, $slug, $entity, $snapshot, $version);
            $stages = $this->store->stages($db, $auth->companyId, $entity->id);
            $target = $stages[$stageId] ?? throw new SmartProcessProblem('sp_invalid_stage');
            $allowed = json_decode($stages[$record->stage_id]->allowed_next_stage_ids, true, flags: JSON_THROW_ON_ERROR);
            if (!in_array($stageId, $allowed, true)) {
                throw new SmartProcessProblem('sp_stage_transition_denied');
            }
            if ($target->on_enter_proc_def_id !== $definition) {
                throw new SmartProcessProblem('sp_stage_definition_changed', 409);
            }
            $this->records->data($db, $auth->companyId, $entity, $target, $this->records->decode($record));
            $fsm = new StateMachine(new TransitionGraph([$record->stage_id => $allowed]), $this->guard, $db,
                static fn (stdClass $row): string => $row->stage_id, 'app.sp_stage_guard_token');
            $changes = ['stage_id' => $stageId, 'version' => $record->version + 1];
            $fsm->fire($record, $stageId, function (stdClass $row, string $target) use ($db, $auth, $changes): void {
                $this->store->updateRecord($db, $auth->companyId, $row->id, ['stage_id' => $target] + $changes);
            });

            if ($definition !== null && $prepared !== null) {
                $instance = $this->workflow->start($db, $auth, $definition, $prepared, $record, $stageId);
                if ($instance !== null) {
                    $this->store->updateRecord($db, $auth->companyId, $record->id, ['active_proc_inst_id' => $instance]);
                }
            }
            $current = $this->store->record($db, $auth->companyId, $entity->id, $record->id);
            $this->events->publish($db, $auth, $slug, 'stage_changed', $current, ['from_stage_id' => $record->stage_id, 'stage_id' => $stageId]);

            return $this->records->project($auth, $current);
        });
    }
}
