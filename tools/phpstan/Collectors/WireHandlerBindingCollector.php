<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/** @implements Collector<Node, array<string, mixed>> */
final class WireHandlerBindingCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $attributes = CallEdgeCollector::attributes($node);
        foreach (['wirehandler', 'wireoperation'] as $name) {
            if (isset($attributes[$name])) {
                return ['operation' => CallEdgeCollector::attributeValue($attributes, $name),
                    'symbol' => $scope->getClassReflection()?->getName(), 'line' => $node->getStartLine()];
            }
        }
        if (!$node instanceof Expr\StaticCall || $node->isFirstClassCallable()) {
            return null;
        }
        $target = CallEdgeCollector::target($node, $scope);
        $route = $node->getArgs()[0]->value ?? null;
        if (!$route instanceof Node\Scalar\String_
            || preg_match('/(?:^|\\\\)Route::(get|post|put|patch|delete)$/i', $target ?? '', $method) !== 1) {
            return null;
        }
        $handler = $node->getArgs()[1]->value ?? null;
        $action = '__invoke';
        if ($handler instanceof Expr\Array_) {
            $methodName = $handler->items[1]->value ?? null;
            $action = $methodName instanceof Node\Scalar\String_ ? $methodName->value : '';
            $handler = $handler->items[0]->value ?? null;
        }
        return ['route' => $route->value, 'method' => strtoupper($method[1]), 'action' => $action,
            'surface' => str_starts_with(ltrim($route->value, '/'), 'internal/') ? 'wire' : 'rest',
            'handler' => $handler instanceof Expr\ClassConstFetch && $handler->class instanceof Node\Name ? $scope->resolveName($handler->class) : null,
            'line' => $node->getStartLine()];
    }
}
