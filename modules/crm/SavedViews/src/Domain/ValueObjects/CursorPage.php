<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Keyset pagination cursor for SavedViews query execution.
 */
final readonly class CursorPage
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param list<string|int|bool|null> $sortValues
     */
    public function __construct(
        public int $limit = 50,
        public ?string $afterId = null,
        public array $sortValues = [],
    ) {
        if ($limit < 1 || $limit > 200) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_page_limit',
                detail: sprintf('Page limit %d must be between 1 and 200.', $limit),
            );
        }

        if ($afterId !== null && preg_match(self::UUID_PATTERN, $afterId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_cursor_id',
                detail: sprintf('Cursor afterId "%s" must be a valid UUID.', $afterId),
            );
        }
    }

    #[\NoDiscard]
    public function clampLimit(int $max = 50): self
    {
        return new self(
            limit: max(1, min($max, $this->limit)),
            afterId: $this->afterId,
            sortValues: $this->sortValues,
        );
    }
}
