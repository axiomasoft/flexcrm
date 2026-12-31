<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain;

use Flex\Kernel\Database\StateMachineSqlGuard;
use Flex\Kernel\StateMachine\InvalidTransitionException;
use Flex\Kernel\StateMachine\StateMachine;
use Flex\Kernel\StateMachine\TransitionGraph;
use Flex\Wire\WireError;
use Illuminate\Database\Connection;

final readonly class DaySessionStateMachine
{
    public function __construct(private StateMachineSqlGuard $guard) {}

    public function fire(Connection $db, object $session, string $target, callable $apply): int
    {
        $machine = new StateMachine(TransitionGraph::fromArray([
            'open' => ['auto_closed', 'pending_confirmation'],
            'auto_closed' => ['pending_confirmation', 'confirmed', 'rejected'],
            'pending_confirmation' => ['confirmed', 'rejected'],
            'confirmed' => ['pending_confirmation'],
            'rejected' => ['pending_confirmation'],
        ]), $this->guard, $db, gucName: 'flexcrm.att_day_fsm_token');

        try {
            return $machine->fire($session, $target, $apply);
        } catch (InvalidTransitionException) {
            throw new WireError('att.day.invalid_transition', 409, 'The requested attendance transition is unavailable.');
        }
    }
}
