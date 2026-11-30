<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/** @implements Collector<Node, array<string, mixed>> */
final class RlsMigrationCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if (!str_contains($scope->getFile(), '/database/migrations/')) {
            return null;
        }
        if ($node instanceof Node\Scalar\String_ && preg_match('/\b(?:CREATE\s+(?:TABLE|POLICY)|ALTER\s+TABLE)\b/i', $node->value) === 1) {
            return ['sql' => $node->value, 'line' => $node->getStartLine()];
        }
        if ($node instanceof Expr\StaticCall && !$node->isFirstClassCallable()) {
            $target = CallEdgeCollector::target($node, $scope);
            if (preg_match('/(?:^|\\\\)Schema::create$/i', $target ?? '') === 1) {
                $table = $node->getArgs()[0]->value ?? null;
                return ['create' => $table instanceof Node\Scalar\String_ ? $table->value : '<dynamic>', 'line' => $node->getStartLine()];
            }
        }
        return null;
    }
}
