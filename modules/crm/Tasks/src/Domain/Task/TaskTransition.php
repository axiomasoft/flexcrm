<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Task;

enum TaskTransition: string
{
    case Start = 'start';
    case Pause = 'pause';
    case Resume = 'resume';
    case Submit = 'submit';
    case Accept = 'accept';
    case Reject = 'reject';
    case Complete = 'complete';
    case Cancel = 'cancel';

    public static function between(string $from, string $to): ?self
    {
        foreach (self::cases() as $action) {
            if ($action->target() === $to && in_array($from, $action->sources(), true)) {
                return $action;
            }
        }

        return null;
    }

    public function target(): string
    {
        return match ($this) {
            self::Start, self::Resume, self::Reject => 'in_progress',
            self::Pause => 'waiting',
            self::Submit => 'review',
            self::Accept, self::Complete => 'done',
            self::Cancel => 'cancelled',
        };
    }

    /** @return list<string> */
    public function sources(): array
    {
        return match ($this) {
            self::Start => ['open'],
            self::Pause, self::Submit, self::Complete => ['in_progress'],
            self::Resume => ['waiting'],
            self::Accept, self::Reject => ['review'],
            self::Cancel => ['open', 'in_progress', 'waiting', 'review'],
        };
    }

    public function assigneeOnly(): bool
    {
        return $this === self::Submit || $this === self::Complete;
    }

    public function reviewDecision(): bool
    {
        return $this === self::Accept || $this === self::Reject;
    }

    /** @return list<string> */
    public function events(): array
    {
        return ['tsk.task.status_changed', ...match ($this) {
            self::Submit => ['tsk.task.submitted_for_review'],
            self::Accept => ['tsk.task.accepted', 'tsk.task.completed'],
            self::Reject => ['tsk.task.rejected'],
            self::Complete => ['tsk.task.completed'],
            default => [],
        }];
    }

    /** @return array<string, list<string>> */
    public static function graph(): array
    {
        $graph = [];
        foreach (self::cases() as $action) {
            foreach ($action->sources() as $from) {
                $graph[$from][] = $action->target();
            }
        }

        return $graph;
    }
}
