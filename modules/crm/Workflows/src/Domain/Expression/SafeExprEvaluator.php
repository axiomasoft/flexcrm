<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Expression;

use FlexCrm\Modules\Workflows\Contracts\SafeExprEvaluator as SafeExprEvaluatorApi;

final class SafeExprEvaluator implements SafeExprEvaluatorApi
{
    public function evaluate(array $expression, array $context, ?array $variables = null): bool
    {
        $ast = SafeExprAst::parse($expression, $variables);

        return $this->boolean($this->read($ast->node, $context, $variables));
    }

    private function read(array $node, array $context, ?array $variables): array
    {
        if (isset($node['money'])) {
            return ['money', $node['money']];
        }
        if (array_key_exists('value', $node)) {
            return [SafeExprAst::literal($node['value'], $node['type'] ?? null), $node['value']];
        }
        if (isset($node['var'])) {
            $value = $context;
            foreach (explode('.', $node['var']) as $part) {
                $value = is_array($value) ? ($value[$part] ?? null) : null;
            }
            $type = $variables[$node['var']] ?? null;
            $actual = SafeExprAst::literal($value, $value !== null && in_array($type, ['decimal', 'money'], true) ? $type : null);
            if ($value !== null && $type !== null && $type !== $actual) {
                throw SafeExprAst::invalid();
            }

            return [$actual, $value];
        }
        [$op, $args] = [$node['op'], $node['args']];
        $left = $this->read($args[0], $context, $variables);
        $result = match ($op) {
            'and' => $this->boolean($left) && $this->boolean($this->read($args[1], $context, $variables)),
            'or' => $this->boolean($left) || $this->boolean($this->read($args[1], $context, $variables)),
            'not' => !$this->boolean($left),
            'is_null' => $left[0] === 'null',
            'is_not_null' => $left[0] !== 'null',
            'in', 'not_in' => $this->containsValue($left, $args[1]['list']) === ($op === 'in'),
            default => $this->compare($op, $left, $this->read($args[1], $context, $variables)),
        };

        return ['bool', $result];
    }

    private function compare(string $op, array $left, array $right): bool
    {
        if ($op === 'eq' || $op === 'neq') {
            return $this->equal($left, $right) === ($op === 'eq');
        }
        [$type, $a] = $left;
        [$otherType, $b] = $right;
        if ($type === 'null' || $otherType === 'null') {
            return false;
        }
        if ($type !== $otherType) {
            throw SafeExprAst::invalid();
        }
        if ($op === 'starts_with' || $op === 'contains') {
            if ($type !== 'string') {
                throw SafeExprAst::invalid();
            }

            return $op === 'starts_with' ? str_starts_with($a, $b) : str_contains($a, $b);
        }
        if ($type === 'money' && $a['currency'] !== $b['currency']) {
            return false;
        }
        if (!in_array($type, ['decimal', 'money'], true)) {
            throw SafeExprAst::invalid();
        }
        $order = $this->numberCompare($type, $a, $b);

        return match ($op) {
            'gt' => $order > 0,
            'gte' => $order >= 0,
            'lt' => $order < 0,
            'lte' => $order <= 0,
            default => throw SafeExprAst::invalid(),
        };
    }

    private function equal(array $left, array $right): bool
    {
        [$type, $a] = $left;
        [$otherType, $b] = $right;

        return $type === $otherType && match ($type) {
            'decimal' => $this->numberCompare($type, $a, $b) === 0,
            'money' => $a['currency'] === $b['currency'] && $this->numberCompare($type, $a, $b) === 0,
            default => $a === $b,
        };
    }

    private function numberCompare(string $type, mixed $a, mixed $b): int
    {
        return SafeExprAst::decimal($type === 'money' ? $a['amount_minor'] : $a)
            ->compareTo(SafeExprAst::decimal($type === 'money' ? $b['amount_minor'] : $b));
    }

    private function containsValue(array $left, array $list): bool
    {
        foreach ($list as $value) {
            if ($this->equal($left, SafeExprAst::listLiteral($value))) {
                return true;
            }
        }

        return false;
    }

    private function boolean(array $value): bool
    {
        if ($value[0] !== 'bool') {
            throw SafeExprAst::invalid();
        }

        return $value[1];
    }
}
