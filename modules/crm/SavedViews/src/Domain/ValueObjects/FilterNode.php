<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Typed AST node for `FilterQuerySpec`: either a logical group (`and`/`or`) or a leaf predicate.
 */
final readonly class FilterNode
{
    public const int MAX_DEPTH = 4;

    public const int MAX_NODES = 50;

    /**
     * @param list<self> $items
     */
    private function __construct(
        public ?string $combinator,
        public array $items,
        public ?string $field,
        public ?string $op,
        public mixed $value,
    ) {}

    /**
     * @param list<self> $items
     */
    #[\NoDiscard]
    public static function group(string $combinator, array $items): self
    {
        $norm = strtolower($combinator);
        if ($norm !== 'and' && $norm !== 'or') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_filter_combinator',
                detail: sprintf('Filter combinator "%s" must be "and" or "or".', $combinator),
                context: ['combinator' => $combinator],
            );
        }

        return new self(
            combinator: $norm,
            items: array_values($items),
            field: null,
            op: null,
            value: null,
        );
    }

    #[\NoDiscard]
    public static function predicate(string $field, string $op, mixed $value = null): self
    {
        return new self(
            combinator: null,
            items: [],
            field: $field,
            op: strtolower($op),
            value: $value,
        );
    }

    #[\NoDiscard]
    public function isGroup(): bool
    {
        return $this->combinator !== null;
    }

    /**
     * @param array<mixed> $raw
     */
    #[\NoDiscard]
    public static function fromArray(array $raw, int $depth = 1, int &$nodeCount = 0): self
    {
        if ($depth > self::MAX_DEPTH) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.filter_depth_exceeded',
                detail: sprintf('Filter AST depth cannot exceed %d levels.', self::MAX_DEPTH),
            );
        }

        if ($raw === []) {
            return self::group('and', []);
        }

        ++$nodeCount;
        if ($nodeCount > self::MAX_NODES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.filter_complexity_exceeded',
                detail: sprintf('Filter AST node count cannot exceed %d nodes.', self::MAX_NODES),
            );
        }

        $combinator = $raw['combinator'] ?? null;
        if (is_string($combinator)) {
            $rawItems = $raw['items'] ?? [];
            if (! is_array($rawItems) || ! array_is_list($rawItems)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.invalid_filter_ast',
                    detail: 'Logical filter group "items" must be a list.',
                );
            }

            $children = [];
            foreach ($rawItems as $child) {
                if (! is_array($child)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'views.invalid_filter_ast',
                        detail: 'Filter AST child node must be an object.',
                    );
                }
                $children[] = self::fromArray($child, $depth + 1, $nodeCount);
            }

            return self::group($combinator, $children);
        }

        $op = $raw['op'] ?? null;
        if (is_string($op) && in_array(strtolower($op), ['and', 'or'], true)) {
            $rawArgs = $raw['args'] ?? [];
            if (! is_array($rawArgs) || ! array_is_list($rawArgs)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.invalid_filter_ast',
                    detail: 'Logical filter group "args" must be a list.',
                );
            }

            $children = [];
            foreach ($rawArgs as $child) {
                if (! is_array($child)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'views.invalid_filter_ast',
                        detail: 'Filter AST child node must be an object.',
                    );
                }
                $children[] = self::fromArray($child, $depth + 1, $nodeCount);
            }

            return self::group($op, $children);
        }

        $field = $raw['field'] ?? null;
        if (! is_string($field) || trim($field) === '' || ! is_string($op) || trim($op) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_filter_ast',
                detail: 'Filter predicate requires non-empty string "field" and "op".',
            );
        }

        return self::predicate($field, $op, $raw['value'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        if ($this->isGroup()) {
            return [
                'combinator' => $this->combinator,
                'items' => array_map(static fn (self $child): array => $child->toArray(), $this->items),
            ];
        }

        return [
            'field' => $this->field,
            'op' => $this->op,
            'value' => $this->value,
        ];
    }
}
