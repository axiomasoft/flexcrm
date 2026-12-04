<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Enums;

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
        return match ($this) {
            self::Open => [self::InProgress, self::Cancelled],
            self::InProgress => [self::Waiting, self::Review, self::Done, self::Cancelled],
            self::Waiting => [self::InProgress, self::Cancelled],
            self::Review => [self::InProgress, self::Done, self::Cancelled],
            self::Done, self::Cancelled => [],
        };
    }

    #[\NoDiscard]
    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTargets(), true);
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
