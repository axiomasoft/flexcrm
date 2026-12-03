<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Single sort criterion inside a SavedView query specification.
 */
final readonly class SortSpecItem
{
    public function __construct(
        public string $field,
        public string $direction = 'asc',
    ) {
        $dir = strtolower($direction);
        if ($dir !== 'asc' && $dir !== 'desc') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_sort_direction',
                detail: sprintf('Sort direction "%s" must be "asc" or "desc".', $direction),
                context: ['field' => $field, 'direction' => $direction],
            );
        }
    }

    public function normalizedDirection(): string
    {
        return strtoupper($this->direction);
    }

    /**
     * @return array{field: string, direction: string}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'direction' => strtolower($this->direction),
        ];
    }
}
