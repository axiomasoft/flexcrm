<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/** @implements Collector<Node, array<string, mixed>> */
final class EloquentTableAccessCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $table = null;
        if ($node instanceof Node\Stmt\ClassLike) {
            $table = CallEdgeCollector::attributeValue(CallEdgeCollector::attributes($node), 'table');
        }
        if ($node instanceof Node\Stmt\Property
            && ($scope->getClassReflection()?->isSubclassOf('Illuminate\Database\Eloquent\Model') ?? false)) {
            foreach ($node->props as $property) {
                if ($property->name->toString() === 'table' && $property->default instanceof Node\Scalar\String_) {
                    $table = $property->default->value;
                }
            }
        }
        $target = CallEdgeCollector::target($node, $scope);
        if ($target !== null && !$node->isFirstClassCallable() && preg_match('/(?:^|\\\\)(?:DB|[A-Za-z]*Connection(?:Interface)?)::table$/i', $target) === 1) {
            $value = $node->getArgs()[0]->value ?? null;
            $table = $value instanceof Node\Scalar\String_ ? $value->value : '<dynamic>';
        }
        return $table === null ? null : ['table' => $table, 'owner' => CallEdgeCollector::owner($scope), 'line' => $node->getStartLine()];
    }
}
