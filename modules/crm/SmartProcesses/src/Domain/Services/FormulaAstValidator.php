<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Validates `formula` custom field ASTs:
 * - Strict operator allowlist (zero `eval`, zero raw SQL, zero floating-point math)
 * - Bounded AST depth (<= 16) and node count (<= 128)
 * - Topological sort acyclicity proof across all formula fields of an entity (`f_a -> f_b -> f_a` rejected)
 */
final readonly class FormulaAstValidator
{
    public const int MAX_AST_DEPTH = 16;

    public const int MAX_AST_NODES = 128;

    /** @var list<string> */
    public const array ALLOWED_OPERATORS = [
        'add',
        'sub',
        'mul',
        'div',
        'min',
        'max',
        'coalesce',
        'concat',
        'if',
        'eq',
        'neq',
        'gt',
        'gte',
        'lt',
        'lte',
        'and',
        'or',
        'not',
        'round_decimal',
    ];

    private const string FIELD_UID_PATTERN = '/\Af_[0-9a-z]{8,32}\z/';

    /**
     * Validates a single formula AST and returns the deduplicated list of referenced `field_uid`s.
     *
     * @param array<string, mixed> $ast
     * @param array<string, string>|null $fieldTypesByUid Optional map of field_uid => field_type for money/float checks
     * @return list<string>
     */
    #[\NoDiscard]
    public function validateAst(array $ast, ?array $fieldTypesByUid = null): array
    {
        $nodesVisited = 0;
        /** @var array<string, true> $refs */
        $refs = [];

        $this->walkNode($ast, 1, $nodesVisited, $refs, $fieldTypesByUid);

        $ordered = array_keys($refs);
        sort($ordered, SORT_STRING);

        return $ordered;
    }

    /**
     * Validates all formula ASTs on an entity and proves the dependency graph is acyclic.
     * Returns a valid topological evaluation order (dependencies first).
     *
     * @param array<string, array<string, mixed>> $formulaAstsByFieldUid Map of formula field_uid => AST
     * @param array<string, string>|null $fieldTypesByUid Optional map of all field_uid => field_type
     * @return list<string>
     */
    #[\NoDiscard]
    public function validateGraph(array $formulaAstsByFieldUid, ?array $fieldTypesByUid = null): array
    {
        /** @var array<string, list<string>> $deps */
        $deps = [];
        /** @var array<string, list<string>> $reverseAdj */
        $reverseAdj = [];
        /** @var array<string, int> $inDegree */
        $inDegree = [];

        foreach (array_keys($formulaAstsByFieldUid) as $uid) {
            $deps[$uid] = [];
            $reverseAdj[$uid] = [];
            $inDegree[$uid] = 0;
        }

        foreach ($formulaAstsByFieldUid as $uid => $ast) {
            $referenced = $this->validateAst($ast, $fieldTypesByUid);
            foreach ($referenced as $refUid) {
                if ($refUid === $uid) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'smart_process.cyclic_formula_dependency',
                        detail: sprintf('Formula field "%s" cannot reference itself.', $uid),
                        context: ['field_uid' => $uid],
                    );
                }

                if ($fieldTypesByUid !== null && ! array_key_exists($refUid, $fieldTypesByUid) && ! array_key_exists($refUid, $formulaAstsByFieldUid)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'smart_process.unknown_formula_field_ref',
                        detail: sprintf('Formula field "%s" references unknown field "%s".', $uid, $refUid),
                        context: ['field_uid' => $uid, 'referenced_field_uid' => $refUid],
                    );
                }

                if (array_key_exists($refUid, $formulaAstsByFieldUid)) {
                    $deps[$uid][] = $refUid;
                    $reverseAdj[$refUid][] = $uid;
                    ++$inDegree[$uid];
                }
            }
        }

        $queue = [];
        foreach ($inDegree as $uid => $deg) {
            if ($deg === 0) {
                $queue[] = $uid;
            }
        }
        sort($queue, SORT_STRING);

        $order = [];
        while ($queue !== []) {
            $curr = array_shift($queue);
            $order[] = $curr;
            foreach ($reverseAdj[$curr] as $dependent) {
                --$inDegree[$dependent];
                if ($inDegree[$dependent] === 0) {
                    $queue[] = $dependent;
                }
            }
        }

        if (count($order) !== count($formulaAstsByFieldUid)) {
            $cycleNodes = array_values(array_keys(array_filter(
                $inDegree,
                static fn (int $deg): bool => $deg > 0,
            )));
            sort($cycleNodes, SORT_STRING);

            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.cyclic_formula_dependency',
                detail: sprintf(
                    'Cyclic dependency detected among formula fields: %s.',
                    implode(', ', $cycleNodes),
                ),
                context: ['cycle_fields' => $cycleNodes],
            );
        }

        return $order;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, true> $refs
     * @param array<string, string>|null $fieldTypesByUid
     */
    private function walkNode(
        array $node,
        int $depth,
        int &$nodesVisited,
        array &$refs,
        ?array $fieldTypesByUid,
    ): void {
        if ($depth > self::MAX_AST_DEPTH) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.formula_ast_too_deep',
                detail: sprintf('Formula AST depth exceeds maximum of %d.', self::MAX_AST_DEPTH),
            );
        }

        ++$nodesVisited;
        if ($nodesVisited > self::MAX_AST_NODES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.formula_ast_too_large',
                detail: sprintf('Formula AST exceeds maximum of %d nodes.', self::MAX_AST_NODES),
            );
        }

        $kind = $node['kind'] ?? null;
        if (! is_string($kind)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_formula_ast',
                detail: 'Every formula AST node must declare a string "kind" (literal|field_ref|op).',
            );
        }

        if ($kind === 'literal') {
            if (! array_key_exists('value', $node)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_formula_ast',
                    detail: 'Formula literal node must contain a "value" key.',
                );
            }
            $value = $node['value'];
            if (is_float($value)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.formula_float_forbidden',
                    detail: 'Floating-point literals are forbidden in formula ASTs; use integer or exact decimal strings.',
                );
            }
            if ($value !== null && ! is_int($value) && ! is_string($value) && ! is_bool($value)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_formula_ast',
                    detail: 'Formula literal value must be int, exact string, bool, or null.',
                );
            }

            return;
        }

        if ($kind === 'field_ref') {
            $fieldUid = $node['field_uid'] ?? null;
            if (! is_string($fieldUid) || preg_match(self::FIELD_UID_PATTERN, $fieldUid) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_formula_ast',
                    detail: 'Formula field_ref node requires a valid "field_uid" matching ^f_[0-9a-z]{8,32}$.',
                );
            }
            $refs[$fieldUid] = true;

            return;
        }

        if ($kind === 'op') {
            $op = $node['op'] ?? null;
            if (! is_string($op) || ! in_array($op, self::ALLOWED_OPERATORS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.forbidden_formula_operator',
                    detail: sprintf('Formula operator "%s" is not permitted.', is_scalar($op) ? (string) $op : get_debug_type($op)),
                );
            }

            $args = $node['args'] ?? null;
            if (! is_array($args) || ! array_is_list($args) || $args === []) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_formula_ast',
                    detail: sprintf('Formula operator "%s" requires a non-empty "args" list.', $op),
                );
            }

            if ($op === 'not' && count($args) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_formula_ast',
                    detail: 'Operator "not" requires exactly 1 argument.',
                );
            }

            if ($op === 'if' && count($args) !== 3) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_formula_ast',
                    detail: 'Operator "if" requires exactly 3 arguments (condition, then, else).',
                );
            }

            if (in_array($op, ['sub', 'div', 'eq', 'neq', 'gt', 'gte', 'lt', 'lte'], true) && count($args) !== 2) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_formula_ast',
                    detail: sprintf('Binary operator "%s" requires exactly 2 arguments.', $op),
                );
            }

            foreach ($args as $arg) {
                if (! is_array($arg)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'smart_process.invalid_formula_ast',
                        detail: sprintf('All arguments of operator "%s" must be AST node objects.', $op),
                    );
                }
                /** @var array<string, mixed> $argNode */
                $argNode = $arg;
                $this->walkNode($argNode, $depth + 1, $nodesVisited, $refs, $fieldTypesByUid);
            }

            return;
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'smart_process.forbidden_formula_operator',
            detail: sprintf('Unsupported or forbidden formula node kind "%s".', $kind),
        );
    }
}
