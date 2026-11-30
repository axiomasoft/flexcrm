<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/** @implements Collector<Node, array<string, mixed>> */
final class CapabilityUseCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $attributes = CallEdgeCollector::attributes($node);
        foreach (['capability', 'requirescapability', 'providescapability'] as $attribute) {
            if (isset($attributes[$attribute])) {
                return ['key' => CallEdgeCollector::attributeValue($attributes, $attribute),
                    'symbol' => $scope->getClassReflection()?->getName(), 'line' => $node->getStartLine()];
            }
        }
        $target = CallEdgeCollector::target($node, $scope);
        if ($target !== null && !$node->isFirstClassCallable() && preg_match('/Capability(?:Registry|Port|Gate)?::(?:allows|require|has|use)$/i', $target) === 1) {
            $value = $node->getArgs()[0]->value ?? null;
            return ['key' => $value instanceof Node\Scalar\String_ ? $value->value : null, 'target' => $target, 'line' => $node->getStartLine()];
        }
        return null;
    }
}
