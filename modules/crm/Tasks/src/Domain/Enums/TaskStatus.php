<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Enums;

use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;

/**
 * Canonical task lifecycle status (`tasks.tsk_tasks.status`).
 */
enum TaskStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case Waiting = 'waiting';
    case Review = 'review';
    case Done = 'done';
    case Cancelled = 'cancelled';

    #[\NoDiscard]
    public function isTerminal(): bool
    {
        return $this === self::Done || $this === self::Cancelled;
    }

    /**
     * @return list<self>
     */
    #[\NoDiscard]
    public function allowedTargets(): array
    {
        return array_values(array_filter(self::cases(), $this->canTransitionTo(...)));
    }

    #[\NoDiscard]
    public function canTransitionTo(self $target): bool
    {
        return TaskTransition::between($this->value, $target->value) !== null;
    }

    /**
     * Transition graph keyed by source state value for `FlexChassis\Kernel\StateMachine\TransitionGraph`.
     *
     * @return array<string, list<string>>
     */
    #[\NoDiscard]
    public static function transitionGraph(): array
    {
        $graph = [];
        foreach (self::cases() as $status) {
            $targets = array_map(
                static fn (self $target): string => $target->value,
                $status->allowedTargets(),
            );
            if ($targets !== []) {
                $graph[$status->value] = $targets;
            }
        }

        return $graph;
    }
}
