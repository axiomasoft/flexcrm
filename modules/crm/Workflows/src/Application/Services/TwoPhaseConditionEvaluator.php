<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Services;

use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;

/**
 * Two-phase AST condition evaluator for `Automation`:
 * - Phase 1: evaluated when the trigger event arrives.
 * - Phase 2: evaluated after `WakeupDriver` delay if `recheck_after_delay = true`,
 *   checking `abort_on_stage_exit` and field condition drift.
 */
final readonly class TwoPhaseConditionEvaluator
{
    public const int MAX_AST_DEPTH = 16;

    /**
     * @param array<string, mixed> $ast
     * @param array<string, mixed> $snapshot
     * @return array{matched: bool, trace: list<array<string, mixed>>}
     */
    #[\NoDiscard]
    public function evaluatePhaseOne(array $ast, array $snapshot): array
    {
        $trace = [];
        $matched = $this->evalNode($ast, $snapshot, $trace, 0);

        return [
            'matched' => $matched,
            'trace' => $trace,
        ];
    }

    /**
     * @param array<string, mixed> $freshSnapshot
     * @return array{proceed: bool, cancel_status: ?AutomationRunStatus, trace: list<array<string, mixed>>}
     */
    #[\NoDiscard]
    public function evaluatePhaseTwo(
        AutomationRule $rule,
        ?string $stageIdAtStart,
        ?string $currentStageId,
        array $freshSnapshot,
    ): array {
        if ($rule->abortOnStageExit && $stageIdAtStart !== null && $currentStageId !== $stageIdAtStart) {
            return [
                'proceed' => false,
                'cancel_status' => AutomationRunStatus::CancelledStageExit,
                'trace' => [[
                    'phase' => 2,
                    'check' => 'stage_exit',
                    'expected_stage_id' => $stageIdAtStart,
                    'actual_stage_id' => $currentStageId,
                    'result' => false,
                ]],
            ];
        }

        if (! $rule->recheckAfterDelay) {
            return [
                'proceed' => true,
                'cancel_status' => null,
                'trace' => [['phase' => 2, 'check' => 'recheck_disabled', 'result' => true]],
            ];
        }

        $eval = $this->evaluatePhaseOne($rule->conditionsAst, $freshSnapshot);
        if (! $eval['matched']) {
            return [
                'proceed' => false,
                'cancel_status' => AutomationRunStatus::CancelledConditionDrift,
                'trace' => $eval['trace'],
            ];
        }

        return [
            'proceed' => true,
            'cancel_status' => null,
            'trace' => $eval['trace'],
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $snapshot
     * @param list<array<string, mixed>> $trace
     */
    private function evalNode(array $node, array $snapshot, array &$trace, int $depth): bool
    {
        if ($depth > self::MAX_AST_DEPTH) {
            $trace[] = ['op' => 'max_depth_exceeded', 'result' => false];

            return false;
        }

        $op = (string) ($node['op'] ?? 'always_true');

        if ($op === 'always_true') {
            $trace[] = ['op' => 'always_true', 'result' => true];

            return true;
        }

        if ($op === 'always_false') {
            $trace[] = ['op' => 'always_false', 'result' => false];

            return false;
        }

        if ($op === 'not') {
            $arg = is_array($node['arg'] ?? null) ? $node['arg'] : ($node['args'][0] ?? []);
            $res = ! (is_array($arg) && $this->evalNode($arg, $snapshot, $trace, $depth + 1));
            $trace[] = ['op' => 'not', 'result' => $res];

            return $res;
        }

        if ($op === 'and' || $op === 'or') {
            $items = is_array($node['items'] ?? null) ? $node['items'] : (is_array($node['args'] ?? null) ? $node['args'] : []);
            $res = $op === 'and';
            foreach ($items as $child) {
                if (! is_array($child)) {
                    continue;
                }
                $childRes = $this->evalNode($child, $snapshot, $trace, $depth + 1);
                if ($op === 'and' && ! $childRes) {
                    $res = false;
                    break;
                }
                if ($op === 'or' && $childRes) {
                    $res = true;
                    break;
                }
            }
            $trace[] = ['op' => $op, 'result' => $res];

            return $res;
        }

        $field = (string) ($node['field'] ?? '');
        $actual = $this->readFieldPath($snapshot, $field);
        $expected = $node['value'] ?? null;

        $result = match ($op) {
            'eq' => $actual === $expected || (is_numeric($actual) && is_numeric($expected) && (string) $actual === (string) $expected),
            'neq' => $actual !== $expected,
            'gt' => is_numeric($actual) && is_numeric($expected) && $actual > $expected,
            'gte' => is_numeric($actual) && is_numeric($expected) && $actual >= $expected,
            'lt' => is_numeric($actual) && is_numeric($expected) && $actual < $expected,
            'lte' => is_numeric($actual) && is_numeric($expected) && $actual <= $expected,
            'in' => is_array($expected) && in_array($actual, $expected, true),
            'contains' => is_string($actual) && is_string($expected) && str_contains($actual, $expected),
            'exists' => $actual !== null,
            default => false,
        };

        $trace[] = [
            'op' => $op,
            'field' => $field,
            'actual' => $actual,
            'expected' => $expected,
            'result' => $result,
        ];

        return $result;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function readFieldPath(array $snapshot, string $path): mixed
    {
        if ($path === '') {
            return null;
        }
        if (array_key_exists($path, $snapshot)) {
            return $snapshot[$path];
        }

        $cursor = $snapshot;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return null;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }
}
