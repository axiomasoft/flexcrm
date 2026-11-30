<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/** @implements Collector<Expr\MethodCall, array<string, mixed>> */
final class ContainerPortBindingCollector implements Collector
{
    public function getNodeType(): string
    {
        return Expr\MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $target = CallEdgeCollector::target($node, $scope);
        if ($node->isFirstClassCallable() || preg_match('/::(?:bind|singleton|scoped|instance)$/i', $target ?? '') !== 1) {
            return null;
        }
        $bindings = [];
        foreach (array_slice($node->getArgs(), 0, 2) as $argument) {
            $value = $argument->value;
            $bindings[] = match (true) {
                $value instanceof Node\Scalar\String_ => $value->value,
                $value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name => $scope->resolveName($value->class),
                default => null,
            };
        }
        if (!isset($bindings[0])) {
            return null;
        }
        $implementation = $bindings[1] ?? null;
        return ['port' => $bindings[0], 'implementation' => $implementation,
            'binding' => $implementation === null ? 'unresolved' : (preg_match('/(?:^|\\\\)Unavailable/i', $implementation) ? 'unavailable' : 'live'),
            'line' => $node->getStartLine()];
    }
}
