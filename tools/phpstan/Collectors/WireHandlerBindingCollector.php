<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * AST Collector #9: Tracks Wire RPC handlers (`#[ExposeWire]`, `#[WireHandler]`,
 * `#[WireOperation]`), HTTP `Route::*` bindings, and async event consumers
 * (`#[EventConsumer]`, `#[HandlesEvent]`, `ConsumerHandler*` implementations)
 * for verification against `contracts/<cell>/wire.json` and `contracts/<cell>/asyncapi.yaml`.
 *
 * @implements Collector<Node, array<string, mixed>>
 */
final class WireHandlerBindingCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $owner = CallEdgeCollector::owner($scope);
        $cell = CallEdgeCollector::cell($scope);
        $attributes = CallEdgeCollector::attributes($node);
        $allAttrs = CallEdgeCollector::allAttributes($node);

        $symbol = $scope->getClassReflection()?->getName();
        if ($node instanceof Node\Stmt\ClassLike && $node->name !== null) {
            $symbol = $node->namespacedName?->toString() ?? $node->name->toString();
        }

        // 1. #[ExposeWire(path: ..., allowedCallers: ..., mutation: ..., method: ...)]
        if (isset($allAttrs['exposewire'])) {
            $args = $allAttrs['exposewire'][0];
            $path = CallEdgeCollector::argStringValue($args, 'path', 0, $scope);
            $mutation = CallEdgeCollector::argBoolValue($args, 'mutation', 2, true);
            $operation = isset($attributes['operation'])
                ? CallEdgeCollector::argStringValue($attributes['operation'], 'id', 0, $scope)
                : $path;

            return [
                'kind' => 'wire_handler',
                'surface' => 'wire',
                'operation' => $operation,
                'route' => $path,
                'method' => $mutation ? 'POST' : 'GET',
                'action' => 'execute',
                'mutation' => $mutation,
                'idempotent' => $this->hasIdempotencyDeclaration($attributes),
                'handler' => $symbol,
                'symbol' => $symbol,
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        // 2. Legacy #[WireHandler] / #[WireOperation]
        foreach (['wirehandler', 'wireoperation'] as $attrName) {
            if (isset($attributes[$attrName])) {
                return [
                    'kind' => 'wire_handler',
                    'surface' => 'wire',
                    'operation' => CallEdgeCollector::attributeValue($attributes, $attrName),
                    'symbol' => $symbol,
                    'handler' => $symbol,
                    'mutation' => isset($attributes['mutation']) || isset($attributes['mutating']),
                    'idempotent' => $this->hasIdempotencyDeclaration($attributes),
                    'owner' => $owner,
                    'cell' => $cell,
                    'line' => $node->getStartLine(),
                ];
            }
        }

        // 3. Async event consumers: #[EventConsumer] / #[HandlesEvent] or ConsumerHandlerInterface implementation
        foreach (['eventconsumer', 'handlesevent', 'subscribestoevent'] as $asyncAttr) {
            if (isset($allAttrs[$asyncAttr])) {
                $args = $allAttrs[$asyncAttr][0];
                $event = CallEdgeCollector::argStringValue($args, 'event', 0, $scope)
                    ?? CallEdgeCollector::argStringValue($args, 'eventType', 0, $scope);
                $dedupKey = CallEdgeCollector::argStringValue($args, 'dedupKey', 1, $scope)
                    ?? CallEdgeCollector::argStringValue($args, 'idempotencyKey', 1, $scope);

                return [
                    'kind' => 'async_consumer',
                    'surface' => 'async',
                    'event' => $event,
                    'consumer' => $symbol,
                    'symbol' => $symbol,
                    'dedup_key' => $dedupKey,
                    'idempotent' => $dedupKey !== null || $this->hasIdempotencyDeclaration($attributes),
                    'owner' => $owner,
                    'cell' => $cell,
                    'line' => $node->getStartLine(),
                ];
            }
        }

        if ($node instanceof Node\Stmt\Class_ && $node->name !== null) {
            foreach ($node->implements as $iface) {
                $ifaceName = $scope->resolveName($iface);
                if (preg_match('/(?:^|\\\\)ConsumerHandler(?:Interface)?\z/', $ifaceName) === 1) {
                    return [
                        'kind' => 'async_consumer',
                        'surface' => 'async',
                        'event' => null,
                        'consumer' => $symbol,
                        'symbol' => $symbol,
                        'idempotent' => true,
                        'owner' => $owner,
                        'cell' => $cell,
                        'line' => $node->getStartLine(),
                    ];
                }
            }
        }

        // 4. Route::get/post/put/patch/delete(...)
        if (! $node instanceof Expr\StaticCall || $node->isFirstClassCallable()) {
            return null;
        }

        $target = CallEdgeCollector::target($node, $scope);
        $route = $node->getArgs()[0]->value ?? null;
        if (! $route instanceof Node\Scalar\String_
            || preg_match('/(?:^|\\\\)Route::(get|post|put|patch|delete)$/i', $target ?? '', $methodMatch) !== 1) {
            return null;
        }

        $handlerExpr = $node->getArgs()[1]->value ?? null;
        $action = '__invoke';
        if ($handlerExpr instanceof Expr\Array_) {
            $methodName = $handlerExpr->items[1]->value ?? null;
            $action = $methodName instanceof Node\Scalar\String_ ? $methodName->value : '';
            $handlerExpr = $handlerExpr->items[0]->value ?? null;
        }

        $resolvedHandler = $handlerExpr instanceof Expr\ClassConstFetch && $handlerExpr->class instanceof Node\Name
            ? $scope->resolveName($handlerExpr->class)
            : null;
        $httpMethod = strtoupper($methodMatch[1]);
        $surface = str_starts_with(ltrim($route->value, '/'), 'internal/') ? 'wire' : 'rest';

        return [
            'kind' => $surface === 'wire' ? 'wire_route' : 'rest_route',
            'route' => $route->value,
            'method' => $httpMethod,
            'action' => $action,
            'surface' => $surface,
            'mutation' => in_array($httpMethod, ['POST', 'PUT', 'PATCH', 'DELETE'], true),
            'handler' => $resolvedHandler,
            'owner' => $owner,
            'cell' => $cell,
            'line' => $node->getStartLine(),
        ];
    }

    /**
     * @param array<string, list<Node\Arg>> $attributes
     */
    private function hasIdempotencyDeclaration(array $attributes): bool
    {
        if (isset($attributes['idempotent'])) {
            return true;
        }
        if (isset($attributes['operation'])) {
            foreach ($attributes['operation'] as $arg) {
                if ($arg->name?->toString() === 'idempotency') {
                    return true;
                }
            }
        }

        return false;
    }
}
