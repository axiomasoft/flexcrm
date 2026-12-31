<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\StateMachine;

use Flex\Kernel\Database\ScopedDatabasePort;
use Flex\Kernel\Database\StateMachineSqlGuard;
use Flex\Kernel\StateMachine\InvalidTransitionException;
use Flex\Kernel\StateMachine\StateMachine;
use Flex\Kernel\StateMachine\TransitionGraph;
use Flex\Wire\WireError;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStateMachine as TaskStateMachineApi;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;

final readonly class TaskStateMachine implements TaskStateMachineApi
{
    public function __construct(
        private ScopedDatabasePort $db,
        private StateMachineSqlGuard $guard,
        private TaskRepository $tasks,
    ) {}

    public function fire(TaskSnapshot $task, TaskTransition $action, ?string $reason): int
    {
        $machine = new StateMachine(TransitionGraph::fromArray(TaskTransition::graph()), $this->guard, $this->db->connection(), gucName: 'flexcrm.fsm_guard_token');
        try {
            return $machine->fire($task, $action->target(), fn (TaskSnapshot $entity): int =>
                $this->tasks->applyTransition($entity, $action, $reason));
        } catch (InvalidTransitionException) {
            throw new WireError('tsk_invalid_transition', 409, 'The requested task transition is unavailable.');
        }
    }
}
