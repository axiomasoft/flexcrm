<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\ValueObjects;

use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Throwable;

/**
 * Typed SavedViews query specification: filter AST, sort criteria, display fields, and creator timezone.
 */
final readonly class FilterQuerySpec
{
    public const int MAX_SORT_FIELDS = 5;

    /**
     * @param list<SortSpecItem> $sortSpec
     * @param list<string> $displayFields
     */
    public function __construct(
        public FilterNode $filter,
        public array $sortSpec = [],
        public array $displayFields = [],
        public string $creatorTimezone = 'UTC',
    ) {
        if (count($sortSpec) > self::MAX_SORT_FIELDS) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.too_many_sort_fields',
                detail: sprintf('Sort specification cannot exceed %d fields.', self::MAX_SORT_FIELDS),
            );
        }

        try {
            new DateTimeZone($creatorTimezone);
        } catch (Throwable $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_timezone',
                detail: sprintf('Invalid creator timezone "%s".', $creatorTimezone),
                context: ['creator_timezone' => $creatorTimezone],
                previous: $e,
            );
        }
    }

    /**
     * @param array<mixed> $filterAst
     * @param list<array<string, mixed>|SortSpecItem> $sortSpec
     * @param list<string> $displayFields
     */
    #[\NoDiscard]
    public static function fromArrays(
        array $filterAst = [],
        array $sortSpec = [],
        array $displayFields = [],
        string $creatorTimezone = 'UTC',
    ): self {
        $nodeCount = 0;
        $root = FilterNode::fromArray($filterAst, 1, $nodeCount);

        $sorts = [];
        foreach ($sortSpec as $item) {
            if ($item instanceof SortSpecItem) {
                $sorts[] = $item;

                continue;
            }
            if (! is_array($item) || ! is_string($item['field'] ?? null) || trim($item['field']) === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.invalid_sort_spec',
                    detail: 'Each sort specification entry must define a non-empty "field" string.',
                );
            }
            $direction = $item['direction'] ?? 'asc';
            if (! is_string($direction)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.invalid_sort_direction',
                    detail: 'Sort direction must be a string.',
                );
            }
            $sorts[] = new SortSpecItem($item['field'], $direction);
        }

        $fields = [];
        foreach ($displayFields as $field) {
            if (! is_string($field) || trim($field) === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.invalid_display_field',
                    detail: 'Display fields must contain only non-empty strings.',
                );
            }
            $fields[] = $field;
        }

        return new self(
            filter: $root,
            sortSpec: $sorts,
            displayFields: array_values(array_unique($fields)),
            creatorTimezone: $creatorTimezone,
        );
    }
}
