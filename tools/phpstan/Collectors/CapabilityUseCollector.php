<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * AST Collector #7: Collects `#[ProvidesCapability]`, `#[RequiresCapability]`,
 * `#[CoversCapability(capability: ..., mode: EvidenceMode::*)]`, and `CapabilityRegistry::*` calls.
 *
 * @implements Collector<Node, array<string, mixed>>
 */
final class CapabilityUseCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $owner = CallEdgeCollector::owner($scope);
        $cell = CallEdgeCollector::cell($scope);
        $symbol = $scope->getClassReflection()?->getName();
        $method = $scope->getFunctionName();

        if ($node instanceof Node\Stmt\ClassLike && $node->name !== null) {
            $symbol = $node->namespacedName?->toString() ?? $node->name->toString();
            $method = null;
        } elseif ($node instanceof Node\Stmt\ClassMethod) {
            $method = $node->name->toString();
        }

        $allAttrs = CallEdgeCollector::allAttributes($node);

        if (isset($allAttrs['coverscapability'])) {
            $args = $allAttrs['coverscapability'][0];
            $key = CallEdgeCollector::argStringValue($args, 'capability', 0, $scope)
                ?? CallEdgeCollector::argStringValue($args, 'id', 0, $scope)
                ?? CallEdgeCollector::argStringValue($args, 'key', 0, $scope);
            $mode = $this->extractEvidenceMode($args, $scope);

            return [
                'kind' => 'covers_capability',
                'key' => $key,
                'mode' => $mode,
                'symbol' => $symbol,
                'method' => $method,
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        foreach (['providescapability' => 'provides_capability', 'requirescapability' => 'requires_capability', 'capability' => 'capability'] as $attrKey => $kind) {
            if (isset($allAttrs[$attrKey])) {
                $args = $allAttrs[$attrKey][0];
                $key = CallEdgeCollector::argStringValue($args, 'capability', 0, $scope)
                    ?? CallEdgeCollector::argStringValue($args, 'id', 0, $scope)
                    ?? CallEdgeCollector::argStringValue($args, 'key', 0, $scope);

                return [
                    'kind' => $kind,
                    'key' => $key,
                    'symbol' => $symbol,
                    'method' => $method,
                    'owner' => $owner,
                    'cell' => $cell,
                    'line' => $node->getStartLine(),
                ];
            }
        }

        $target = CallEdgeCollector::target($node, $scope);
        if ($target !== null && $node instanceof Expr\CallLike && ! $node->isFirstClassCallable()
            && preg_match('/Capability(?:Registry|Port|Gate)?::(?:allows|require|has|use)$/i', $target) === 1) {
            $value = $node->getArgs()[0]->value ?? null;
            $key = $value instanceof Node\Scalar\String_ ? $value->value : null;
            if ($key === null && $value !== null) {
                $consts = $scope->getType($value)->getConstantStrings();
                $key = $consts !== [] ? $consts[0]->getValue() : null;
            }

            return [
                'kind' => 'capability_call',
                'key' => $key,
                'target' => $target,
                'symbol' => $symbol,
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        return null;
    }

    /**
     * @param list<Node\Arg> $args
     */
    private function extractEvidenceMode(array $args, Scope $scope): ?string
    {
        foreach ($args as $idx => $arg) {
            if ($arg->name?->toString() !== 'mode' && ! ($arg->name === null && $idx === 1)) {
                continue;
            }
            $val = $arg->value;
            if ($val instanceof Node\Scalar\String_) {
                return $val->value;
            }
            if ($val instanceof Expr\ClassConstFetch && $val->name instanceof Node\Identifier) {
                $cls = $val->class instanceof Node\Name ? $val->class->getLast() : '';

                return ($cls !== '' ? $cls.'::' : '').$val->name->toString();
            }
            $consts = $scope->getType($val)->getConstantStrings();
            if ($consts !== []) {
                return $consts[0]->getValue();
            }
        }

        return null;
    }
}
