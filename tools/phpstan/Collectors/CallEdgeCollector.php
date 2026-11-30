<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/** @implements Collector<Node, array<string, mixed>> */
final class CallEdgeCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public static function target(Node $node, Scope $scope): ?string
    {
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            return $node->name->toString();
        }
        if (($node instanceof Expr\StaticCall || $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall)
            && $node->name instanceof Node\Identifier) {
            $class = $node instanceof Expr\StaticCall && $node->class instanceof Node\Name
                ? $scope->resolveName($node->class)
                : ($node instanceof Expr\StaticCall ? '' : implode('|', $scope->getType($node->var)->getObjectClassNames()));
            if ($class === '' && !$node instanceof Expr\StaticCall && $node->var instanceof Expr\PropertyFetch
                && $node->var->name instanceof Node\Identifier) {
                $class = $node->var->name->toString();
            }
            return $class.'::'.$node->name->toString();
        }
        return null;
    }

    public static function transaction(string $target): bool
    {
        return preg_match('/(?:^|\\\\)(?:DB|.*Connection(?:Interface)?)::transaction$|(?:^|\\\\)TenantSqlTransaction::run$/i', $target) === 1
            || str_ends_with(strtolower($target), '::transaction');
    }

    public static function attributes(Node $node): array
    {
        $attributes = [];
        foreach ($node->attrGroups ?? [] as $group) {
            foreach ($group->attrs as $attribute) {
                $names = explode('\\', $attribute->name->toString());
                $attributes[strtolower(end($names))] = $attribute->args;
            }
        }
        return $attributes;
    }

    public static function attributeValue(array $attributes, string $attribute): ?string
    {
        $value = $attributes[$attribute][0]->value ?? null;
        return $value instanceof Node\Scalar\String_ ? $value->value : null;
    }

    public static function owner(Scope $scope): ?string
    {
        if (preg_match('~/modules/(?:[^/]+)/([^/]+)/~', $scope->getFile(), $match) === 1) {
            return $match[1];
        }
        return null;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($node instanceof Node\Stmt\ClassLike && $node->name !== null) {
            return ['symbol' => $node->namespacedName?->toString() ?? $node->name->toString(), 'line' => $node->getStartLine()];
        }
        $target = self::target($node, $scope);
        if ($target === null || $node->isFirstClassCallable()) {
            return null;
        }
        $fact = ['target' => $target, 'line' => $node->getStartLine(), 'inside_tx_closure' => false];
        if (!self::transaction($target)) {
            return $fact;
        }
        $edges = $ranges = [];
        foreach ($node->getArgs() as $arg) {
            if (!$arg->value instanceof Expr\Closure && !$arg->value instanceof Expr\ArrowFunction) {
                continue;
            }
            $ranges[] = [$arg->value->getStartFilePos(), $arg->value->getEndFilePos()];
            $deferred = [];
            $calls = (new NodeFinder())->find($arg->value, static fn (Node $child): bool => $child instanceof Expr\CallLike);
            foreach ($calls as $call) {
                $called = self::target($call, $scope);
                if ($called !== null && str_ends_with(strtolower($called), '::aftercommit') && !$call->isFirstClassCallable()) {
                    foreach ($call->getArgs() as $callback) {
                        if ($callback->value instanceof Expr\Closure || $callback->value instanceof Expr\ArrowFunction) {
                            $deferred[] = [$callback->value->getStartFilePos(), $callback->value->getEndFilePos()];
                        }
                    }
                }
            }
            foreach ($calls as $call) {
                if (array_filter($deferred, static fn (array $range): bool => $call->getStartFilePos() >= $range[0] && $call->getEndFilePos() <= $range[1])) {
                    continue;
                }
                $edge = self::target($call, $scope);
                if ($edge !== null && !$call->isFirstClassCallable()) {
                    $edges[] = [
                        'target' => $edge, 'line' => $call->getStartLine(),
                        'inside_tx_closure' => true, 'owner' => self::owner($scope),
                    ];
                }
            }
        }
        return $fact + ['transaction_edges' => $edges, 'unresolved_callback' => $ranges === [], 'owner' => self::owner($scope)];
    }
}
