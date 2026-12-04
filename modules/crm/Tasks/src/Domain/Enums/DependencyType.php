<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Enums;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Canonical Gantt / DAG dependency link types (`FS`, `SS`, `FF`, `SF`).
 */
enum DependencyType: string
{
    case FinishToStart = 'FS';
    case StartToStart = 'SS';
    case FinishToFinish = 'FF';
    case StartToFinish = 'SF';

    #[\NoDiscard]
    public static function fromInput(string $raw): self
    {
        $normalized = strtoupper(trim($raw));
        $case = self::tryFrom($normalized);
        if ($case === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_dependency_type',
                detail: sprintf('Dependency type "%s" is unsupported; expected FS, SS, FF, or SF.', $raw),
                context: ['dependency_type' => $normalized],
            );
        }

        return $case;
    }

    /**
     * Predecessor boundary anchored by this dependency edge.
     */
    #[\NoDiscard]
    public function anchorBoundary(): string
    {
        return match ($this) {
            self::FinishToStart, self::FinishToFinish => 'finish',
            self::StartToStart, self::StartToFinish => 'start',
        };
    }

    /**
     * Successor boundary constrained by this dependency edge.
     */
    #[\NoDiscard]
    public function constrainedBoundary(): string
    {
        return match ($this) {
            self::FinishToStart, self::StartToStart => 'start',
            self::FinishToFinish, self::StartToFinish => 'finish',
        };
    }
}
