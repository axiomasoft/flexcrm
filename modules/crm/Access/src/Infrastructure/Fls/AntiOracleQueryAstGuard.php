<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Fls;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Contracts\SearchFieldGuard;

final class AntiOracleQueryAstGuard implements SearchFieldGuard
{
    private const array LOGICAL = ['$and', '$or', '$nor'];
    private const array COMPARISONS = ['eq', 'ne', 'lt', 'lte', 'gt', 'gte', 'in', 'not_in', 'like', 'prefix', 'contains', 'is_null'];
    private const array AGGREGATES = ['count', 'sum', 'avg', 'min', 'max', 'count_distinct'];

    public function assertAllowed(ResolvedFieldPolicy $policy, array $query): void
    {
        foreach (array_intersect_key($query, array_flip(['filter', 'sort', 'group_by', 'distinct', 'agg'])) as $kind => $value) {
            match ($kind) {
                'filter' => $this->filter($policy, $value),
                'agg' => $this->aggregates($policy, $value),
                default => $this->fields($policy, $value, $kind === 'sort'),
            };
        }
    }

    public function assertField(ResolvedFieldPolicy $policy, string $field): void
    {
        if ($policy->mode($field)->rank() < FieldPolicyMode::ReadOnly->rank() || $policy->hasChildren($field)) {
            throw self::invalid();
        }
    }

    private function filter(ResolvedFieldPolicy $policy, mixed $node, string $prefix = '', int $depth = 0): void
    {
        if (!is_array($node) || $node === [] || array_is_list($node) || $depth >= 32) {
            throw self::invalid();
        }
        foreach ($node as $key => $child) {
            if (in_array($key, self::LOGICAL, true)) {
                if (!is_array($child) || !array_is_list($child) || $child === []) {
                    throw self::invalid();
                }
                foreach ($child as $branch) {
                    $this->filter($policy, $branch, $prefix, $depth + 1);
                }
                continue;
            }
            if (!is_string($key) || !ResolvedFieldPolicy::validPath($key)) {
                throw self::invalid();
            }
            $field = $prefix === '' ? $key : $prefix.'.'.$key;
            if (is_array($child) && $policy->hasChildren($field)) {
                $this->filter($policy, $child, $field, $depth + 1);
                continue;
            }
            $this->assertField($policy, $field);
            if (is_array($child)) {
                $this->comparisons($child);
            } elseif (!is_scalar($child) && $child !== null) {
                throw self::invalid();
            }
        }
    }

    private function comparisons(array $node): void
    {
        if ($node === []) {
            throw self::invalid();
        }
        foreach ($node as $op => $value) {
            if (!in_array($op, self::COMPARISONS, true)) {
                throw self::invalid();
            }
            if (in_array($op, ['in', 'not_in'], true)) {
                if (!is_array($value) || !array_is_list($value) || $value === []) {
                    throw self::invalid();
                }
                foreach ($value as $element) {
                    if (!is_scalar($element) && $element !== null) {
                        throw self::invalid();
                    }
                }
            } elseif (!is_scalar($value) && $value !== null) {
                throw self::invalid();
            }
        }
    }

    private function fields(ResolvedFieldPolicy $policy, mixed $value, bool $sort = false): void
    {
        $fields = is_string($value) ? explode(',', $value) : $value;
        if (!is_array($fields) || !array_is_list($fields) || $fields === []) {
            throw self::invalid();
        }
        foreach ($fields as $field) {
            if (!is_string($field)) {
                throw self::invalid();
            }
            $this->assertField($policy, $sort && str_starts_with($field, '-') ? substr($field, 1) : $field);
        }
    }

    private function aggregates(ResolvedFieldPolicy $policy, mixed $value): void
    {
        if (!is_array($value) || $value === [] || array_is_list($value)) {
            throw self::invalid();
        }
        foreach ($value as $op => $fields) {
            if (!in_array($op, self::AGGREGATES, true)) {
                throw self::invalid();
            }
            $this->fields($policy, $fields);
        }
    }

    public function invalidField(): never
    {
        throw self::invalid();
    }

    public static function invalid(): WireError
    {
        return new WireError('invalid_query_field', 400, 'The requested query field is unavailable.');
    }
}
