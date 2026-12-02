<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * AST Collector #6: Collects `#[RequiresPermission]` (class & method level, repeatable,
 * named/positional) and AzGuard `authorize()`/`deny()` calls against `contracts/<cell>/permissions.json`.
 *
 * @implements Collector<Node, array<string, mixed>>
 */
final class AzGuardPermissionCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public static function azGuard(string $target): bool
    {
        return preg_match('/(?:AzGuard(?:Port|Authorizer)?|\bauthorizer)::(?:authorize|deny|check|can)$/i', $target) === 1;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $owner = CallEdgeCollector::owner($scope);
        $cell = CallEdgeCollector::cell($scope);
        $attributes = CallEdgeCollector::attributes($node);
        $allAttrs = CallEdgeCollector::allAttributes($node);
        $target = CallEdgeCollector::target($node, $scope);
        $handler = $scope->getClassReflection()?->getName();

        // 1. Direct runtime calls to AzGuard::authorize(...) / AzGuard::deny(...)
        if ($target !== null && $node instanceof Node\Expr\CallLike && ! $node->isFirstClassCallable() && self::azGuard($target)) {
            $argExpr = $node->getArgs()[0]->value ?? null;
            $key = null;
            if ($argExpr instanceof Node\Scalar\String_) {
                $key = $argExpr->value;
            } elseif ($argExpr !== null) {
                $consts = $scope->getType($argExpr)->getConstantStrings();
                $key = $consts !== [] ? $consts[0]->getValue() : null;
            }

            return [
                'kind' => 'azguard_call',
                'handler' => $handler,
                'target' => $target,
                'action_kind' => str_ends_with(strtolower($target), '::deny') ? 'deny' : 'authorize',
                'key' => $key,
                'inside_tx_closure' => false,
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        // 2. Class-level #[RequiresPermission] declarations (e.g. on *Action / *Query)
        if ($node instanceof Node\Stmt\Class_ && isset($allAttrs['requirespermission'])) {
            $keys = [];
            foreach ($allAttrs['requirespermission'] as $args) {
                $k = CallEdgeCollector::argStringValue($args, 'permissionKey', 0, $scope)
                    ?? CallEdgeCollector::argStringValue($args, 'permission', 0, $scope);
                if ($k !== null) {
                    $keys[] = $k;
                }
            }
            $className = $node->namespacedName?->toString() ?? ($node->name?->toString() ?? $handler);

            return [
                'kind' => 'azguard_attribute',
                'handler' => $className,
                'method' => 'execute',
                'permissions' => array_values(array_unique($keys)),
                'key' => $keys[0] ?? null,
                'mutating' => str_ends_with((string) $className, 'Action'),
                'authorized' => $keys !== [],
                'exempt' => isset($attributes['publicendpoint']) || isset($attributes['systeminternalonly']),
                'entitlement' => CallEdgeCollector::attributeValue($attributes, 'requiresentitlement'),
                'inside_tx_closure' => false,
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        // 3. Method-level handler / controller authorization analysis
        if (! $node instanceof Node\Stmt\ClassMethod) {
            return null;
        }

        $permissions = [];
        foreach ($allAttrs['requirespermission'] ?? [] as $args) {
            $k = CallEdgeCollector::argStringValue($args, 'permissionKey', 0, $scope)
                ?? CallEdgeCollector::argStringValue($args, 'permission', 0, $scope);
            if ($k !== null) {
                $permissions[] = $k;
            }
        }

        $classAttributes = $scope->getClassReflection()?->getNativeReflection()->getAttributes() ?? [];
        foreach ($classAttributes as $attribute) {
            $parts = explode('\\', $attribute->getName());
            $shortLower = strtolower((string) end($parts));
            $attributes[$shortLower] ??= [];
            if ($shortLower === 'requirespermission') {
                $attrArgs = $attribute->getArguments();
                $p = $attrArgs['permissionKey'] ?? $attrArgs[0] ?? null;
                if (is_string($p) && $p !== '') {
                    $permissions[] = $p;
                }
            }
        }

        $method = $node->name->toString();
        $mutating = isset($attributes['mutation'], $attributes['wirehandler'])
            || isset($attributes['mutating'])
            || (isset($attributes['mcptool']) && preg_match('/^(?:create|update|delete|execute|mutate|write)/i', $method) === 1)
            || (str_ends_with($handler ?? '', 'Controller') && in_array(strtolower($method), ['store', 'update', 'destroy', 'create', 'delete'], true));

        $authorized = isset($attributes['requirespermission']) || $permissions !== [];

        // Inspect direct statements (not uninvoked nested closures) for AzGuard::authorize calls
        foreach ((new NodeFinder())->findInstanceOf($node->stmts ?? [], Node\Expr\CallLike::class) as $call) {
            if ($call->isFirstClassCallable()) {
                continue;
            }
            $called = CallEdgeCollector::target($call, $scope);
            if ($called !== null && self::azGuard($called) && str_ends_with(strtolower($called), '::authorize')) {
                $authorized = true;
            }
        }

        if (! $mutating && ! $authorized && ! isset($attributes['publicendpoint']) && ! isset($attributes['systeminternalonly'])) {
            return null;
        }

        return [
            'kind' => 'azguard_method',
            'handler' => $handler,
            'method' => $method,
            'permissions' => array_values(array_unique($permissions)),
            'key' => $permissions[0] ?? null,
            'mutating' => $mutating,
            'authorized' => $authorized,
            'exempt' => isset($attributes['publicendpoint']) || isset($attributes['systeminternalonly']),
            'entitlement' => CallEdgeCollector::attributeValue($attributes, 'requiresentitlement'),
            'inside_tx_closure' => false,
            'owner' => $owner,
            'cell' => $cell,
            'line' => $node->getStartLine(),
        ];
    }
}
