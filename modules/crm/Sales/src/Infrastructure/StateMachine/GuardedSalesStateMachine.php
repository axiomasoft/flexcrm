<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\StateMachine;

use Closure;
use FlexCMS\Kernel\Database\ScopedDatabasePort;
use FlexCMS\Kernel\Database\StateMachineSqlGuard;
use FlexCMS\Kernel\StateMachine\InvalidTransitionException;
use FlexCMS\Kernel\StateMachine\StateMachine;
use FlexCMS\Kernel\StateMachine\TransitionGraph;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesStateMachine;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

final readonly class GuardedSalesStateMachine implements SalesStateMachine
{
    public function __construct(private ScopedDatabasePort $database, private StateMachineSqlGuard $guard) {}

    public function fire(SalesEntity $entity, string $from, string $to, Closure $write): array
    {
        $db = $this->database->connection();
        $hasV2 = (bool) $db->scalar("SELECT pg_catalog.to_regclass('sales.stages') IS NOT NULL", [], false);
        $table = $hasV2 ? 'sales.'.$entity->value.'s' : $entity->table();
        $machine = new StateMachine(TransitionGraph::fromArray($entity->transitions()), $this->guard, [$table], $db, gucName: 'flexcrm.fsm_guard_token');
        try {
            return $machine->fire((object) ['status' => $from], $to, static fn (): array => $write());
        } catch (InvalidTransitionException) {
            throw SalesProblems::fromCode('invalid_stage_transition', 409, 'The requested status transition is unavailable.');
        }
    }
}
