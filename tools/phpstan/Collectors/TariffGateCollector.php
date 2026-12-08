<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\ObjectType;

/**
 * AST Collector #5: entitlement declarations and runtime tariff checks.
 *
 * @implements Collector<Node, array<string, mixed>>
 */
final class TariffGateCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($node instanceof Node\Attribute) {
            $fact = self::attribute($node, $scope);
        } elseif ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall) {
            $fact = self::runtimeCall($node, $scope);
        } else {
            return null;
        }
        if ($fact === null) {
            return null;
        }

        return $fact + [
            'handler' => $scope->getClassReflection()?->getName(),
            'method' => $scope->getFunctionName(),
            'owner' => CallEdgeCollector::owner($scope),
            'cell' => CallEdgeCollector::cell($scope),
            'line' => $node->getStartLine(),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function attribute(Node\Attribute $attribute, Scope $scope): ?array
    {
        $class = $scope->resolveName($attribute->name);
        $parts = explode('\\', $class);
        $name = strtolower($parts[array_key_last($parts)]);
        $args = $attribute->args;
        if ($name === 'requiresentitlement') {
            $feature = CallEdgeCollector::argStringValue($args, 'featureKey', 0, $scope);
            if ($class === RequiresEntitlement::class) {
                $quota = null;
                $slot = CallEdgeCollector::argStringValue($args, 'requiredSlot', 1, $scope);
            } else {
                $quota = CallEdgeCollector::argStringValue($args, 'quotaKey', 1, $scope);
                $slot = CallEdgeCollector::argStringValue($args, 'appSlot', 2, $scope);
            }

            return [
                'kind' => 'tariff_entitlement', 'key' => $feature ?? $quota ?? $slot,
                'feature_key' => $feature, 'quota_key' => $quota, 'app_slot' => $slot,
                'requires_user_seat' => CallEdgeCollector::argBoolValue($args, 'requiresUserSeat', 3, false),
            ];
        }

        $parameter = match ($name) {
            'requirestarifffeature' => ['tariff_feature', 'feature_key', 'featureKey', 'feature'],
            'requiresquota' => ['tariff_quota', 'quota_key', 'quotaKey', 'key'],
            'requiresappseat' => ['tariff_app_seat', 'app_slot', 'appSlot', 'slot'],
            default => null,
        };
        if ($parameter === null) {
            return null;
        }
        [$kind, $field, $name, $alias] = $parameter;
        $key = CallEdgeCollector::argStringValue($args, $name, 0, $scope)
            ?? CallEdgeCollector::argStringValue($args, $alias, 0, $scope);
        $fact = ['kind' => $kind, 'key' => $key, $field => $key];
        if ($field === 'app_slot') {
            $fact['requires_user_seat'] = true;
        }

        return $fact;
    }

    /** @return array<string, mixed>|null */
    private static function runtimeCall(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, Scope $scope): ?array
    {
        if (! $node->name instanceof Node\Identifier || $node->isFirstClassCallable()) {
            return null;
        }
        $parameter = match (strtolower($node->name->toString())) {
            'hasfeature', 'requirefeature' => ['feature_key', 'featureKey', 1],
            'limitfor' => ['quota_key', 'quotaKey', 1],
            'requireappseat' => ['app_slot', 'appSlot', 2],
            default => null,
        };
        if ($parameter === null) {
            return null;
        }
        $target = CallEdgeCollector::target($node, $scope);
        if ($target === null) {
            return null;
        }
        if (preg_match('/(?:TariffGate(?:Port)?|tariff)::/i', $target) !== 1) {
            if ($node instanceof Node\Expr\StaticCall || ! (new ObjectType(TariffGatePort::class))->isSuperTypeOf($scope->getType($node->var))->yes()) {
                return null;
            }
        }

        [$field, $name, $position] = $parameter;
        $key = CallEdgeCollector::argStringValue($node->getArgs(), $name, $position, $scope);

        return ['kind' => 'tariff_call', 'target' => $target, 'key' => $key, $field => $key];
    }
}
