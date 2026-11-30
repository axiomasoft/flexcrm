<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/** @implements Collector<Node, array<string, mixed>> */
final class TariffGateCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $attributes = CallEdgeCollector::attributes($node);
        if (isset($attributes['requiresentitlement'])) {
            return ['key' => CallEdgeCollector::attributeValue($attributes, 'requiresentitlement'),
                'handler' => $scope->getClassReflection()?->getName(), 'method' => $scope->getFunctionName(), 'line' => $node->getStartLine()];
        }
        $target = CallEdgeCollector::target($node, $scope);
        if ($target === null || $node->isFirstClassCallable() || preg_match('/(?:TariffGate(?:Port)?|tariff)::(?!class\b)[a-z_]+$/i', $target) !== 1) {
            return null;
        }
        $key = $node->getArgs()[0]->value ?? null;
        return ['key' => $key instanceof Node\Scalar\String_ ? $key->value : null,
            'handler' => $scope->getClassReflection()?->getName(), 'method' => $scope->getFunctionName(), 'line' => $node->getStartLine()];
    }
}
