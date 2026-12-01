<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Template;

use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyType;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;

final readonly class TemplateNode
{
    /** @param list<array{predecessor_node_key: string, dependency_type: string, lag_minutes: int}> $dependencies */
    private function __construct(
        public string $key,
        public ?string $parentKey,
        public string $title,
        public int $startOffset,
        public int $dueOffset,
        public string $calendarMode,
        public array $dependencies,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        $key = $row['node_key'] ?? null;
        $parent = $row['parent_node_key'] ?? null;
        $title = $row['title'] ?? null;
        $start = self::minutes($row['relative_start_offset_min'] ?? 0);
        $due = self::minutes($row['relative_due_offset_min'] ?? $start);
        $mode = $row['calendar_mode'] ?? 'calendar';
        $dependencies = $row['intra_dependencies_json'] ?? [];
        if (!self::validKey($key) || ($parent !== null && !self::validKey($parent))
            || !is_string($title) || trim($title) === '' || mb_strlen($title) > 255 || $due < $start
            || !in_array($mode, ['calendar', 'business'], true) || !is_array($dependencies)
            || !array_is_list($dependencies) || count($dependencies) > 99) {
            throw TaskRuleViolation::invalidInput('Invalid template node.', 'validation_failed');
        }
        $edges = [];
        foreach ($dependencies as $edge) {
            $from = is_array($edge) ? ($edge['predecessor_node_key'] ?? null) : null;
            $type = is_array($edge) ? ($edge['dependency_type'] ?? 'FS') : null;
            if (!self::validKey($from) || !is_string($type) || DependencyType::tryFrom($type) === null
                || isset($edges[$from])) {
                throw TaskRuleViolation::invalidInput('Invalid or duplicate intra-template dependency.', 'validation_failed');
            }
            $edges[$from] = [
                'predecessor_node_key' => $from,
                'dependency_type' => $type,
                'lag_minutes' => self::minutes($edge['lag_minutes'] ?? 0),
            ];
        }

        return new self($key, $parent, trim($title), $start, $due, $mode, array_values($edges));
    }

    /** @return array<string, mixed> */
    public function fields(): array
    {
        return [
            'node_key' => $this->key, 'parent_node_key' => $this->parentKey, 'title' => $this->title,
            'relative_start_offset_min' => $this->startOffset, 'relative_due_offset_min' => $this->dueOffset,
            'calendar_mode' => $this->calendarMode, 'intra_dependencies_json' => $this->dependencies,
        ];
    }

    /** @phpstan-assert-if-true string $key */
    private static function validKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/\A[a-zA-Z_][a-zA-Z0-9_-]{0,63}\z/', $key) === 1;
    }

    private static function minutes(mixed $value): int
    {
        $minutes = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => -2147483648, 'max_range' => 2147483647]]);
        if ((!is_int($value) && !is_string($value)) || $minutes === false) {
            throw TaskRuleViolation::invalidInput('Invalid template minute offset.', 'validation_failed');
        }

        return $minutes;
    }
}
