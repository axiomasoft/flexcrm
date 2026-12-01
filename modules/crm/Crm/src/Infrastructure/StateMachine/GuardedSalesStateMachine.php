<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Infrastructure\StateMachine;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\StateMachine\InvalidTransitionException;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use FlexCrm\Modules\Crm\Application\Stage\Ports\SalesStateMachine;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;
use FlexCrm\Modules\Crm\Domain\Stage\SalesEntity;

final readonly class GuardedSalesStateMachine implements SalesStateMachine
{
    public function __construct(private ScopedDatabasePort $database, private StateMachineSqlGuard $guard) {}

    public function fire(SalesEntity $entity, string $from, string $to, Closure $write): array
    {
        $machine = new StateMachine(TransitionGraph::fromArray($entity->transitions()), $this->guard, $this->database->connection());
        try {
            return $machine->fire((object) ['status' => $from], $to, static fn (): array => $write());
        } catch (InvalidTransitionException) {
            throw new CrmProblem('invalid_stage_transition', 409, 'The requested status transition is unavailable.');
        }
    }
}
