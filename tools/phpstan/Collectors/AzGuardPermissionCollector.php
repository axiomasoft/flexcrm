<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/** @implements Collector<Node, array<string, mixed>> */
final class AzGuardPermissionCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public static function azGuard(string $target): bool
    {
        return preg_match('/(?:AzGuard(?:Port)?|\bauthorizer)::(?:authorize|deny)$/i', $target) === 1;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $attributes = CallEdgeCollector::attributes($node);
        $target = CallEdgeCollector::target($node, $scope);
        $handler = $scope->getClassReflection()?->getName();
        $fact = ['handler' => $handler, 'line' => $node->getStartLine(), 'inside_tx_closure' => false];
        if ($target !== null && !$node->isFirstClassCallable() && self::azGuard($target)) {
            $value = $node->getArgs()[0]->value ?? null;
            return $fact + ['target' => $target, 'key' => $value instanceof Node\Scalar\String_ ? $value->value : null];
        }
        if (!$node instanceof Node\Stmt\ClassMethod) {
            return null;
        }
        $classAttributes = $scope->getClassReflection()?->getNativeReflection()->getAttributes() ?? [];
        foreach ($classAttributes as $attribute) {
            $parts = explode('\\', $attribute->getName());
            $attributes[strtolower(end($parts))] ??= [];
        }
        $method = $node->name->toString();
        $mutating = isset($attributes['mutation'], $attributes['wirehandler']) || isset($attributes['mutating'])
            || (isset($attributes['mcptool']) && preg_match('/^(?:create|update|delete|execute|mutate|write)/i', $method) === 1)
            || (str_ends_with($handler ?? '', 'Controller') && in_array(strtolower($method), ['store', 'update', 'destroy', 'create', 'delete'], true));
        $authorized = isset($attributes['requirespermission']);
        foreach ((new NodeFinder())->findInstanceOf($node->stmts ?? [], Node\Expr\CallLike::class) as $call) {
            $called = CallEdgeCollector::target($call, $scope);
            if ($called !== null && self::azGuard($called) && str_ends_with(strtolower($called), '::authorize')) {
                $authorized = true;
            }
        }
        return $mutating || $authorized || isset($attributes['publicendpoint']) || isset($attributes['systeminternalonly']) ? $fact + [
            'method' => $method, 'mutating' => $mutating, 'authorized' => $authorized,
            'exempt' => isset($attributes['publicendpoint']) || isset($attributes['systeminternalonly']),
            'entitlement' => CallEdgeCollector::attributeValue($attributes, 'requiresentitlement'),
        ] : null;
    }
}
