<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * AST Collector #5: Collects `#[RequiresEntitlement]`, `#[RequiresTariffFeature]`,
 * `#[RequiresQuota]`, `#[RequiresAppSeat]`, and runtime `TariffGate*` calls.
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
        $owner = CallEdgeCollector::owner($scope);
        $cell = CallEdgeCollector::cell($scope);
        $handler = $scope->getClassReflection()?->getName();
        $method = $scope->getFunctionName();
        $allAttrs = CallEdgeCollector::allAttributes($node);

        if ($node instanceof Node\Stmt\ClassLike && $node->name !== null) {
            $handler = $node->namespacedName?->toString() ?? $node->name->toString();
            $method = null;
        } elseif ($node instanceof Node\Stmt\ClassMethod) {
            $method = $node->name->toString();
        }

        // 1. #[RequiresEntitlement(featureKey: ..., quotaKey: ..., appSlot: ..., requiresUserSeat: ...)]
        if (isset($allAttrs['requiresentitlement'])) {
            $args = $allAttrs['requiresentitlement'][0];
            $featureKey = CallEdgeCollector::argStringValue($args, 'featureKey', 0, $scope);
            $quotaKey = CallEdgeCollector::argStringValue($args, 'quotaKey', 1, $scope);
            $appSlot = CallEdgeCollector::argStringValue($args, 'appSlot', 2, $scope);
            $requiresUserSeat = CallEdgeCollector::argBoolValue($args, 'requiresUserSeat', 3, false);
            $primaryKey = $featureKey ?? $quotaKey ?? $appSlot;

            return [
                'kind' => 'tariff_entitlement',
                'key' => $primaryKey,
                'feature_key' => $featureKey,
                'quota_key' => $quotaKey,
                'app_slot' => $appSlot,
                'requires_user_seat' => $requiresUserSeat,
                'handler' => $handler,
                'method' => $method,
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        // 2. #[RequiresTariffFeature('...')]
        if (isset($allAttrs['requirestarifffeature'])) {
            $args = $allAttrs['requirestarifffeature'][0];
            $featureKey = CallEdgeCollector::argStringValue($args, 'featureKey', 0, $scope)
                ?? CallEdgeCollector::argStringValue($args, 'feature', 0, $scope);

            return [
                'kind' => 'tariff_feature',
                'key' => $featureKey,
                'feature_key' => $featureKey,
                'handler' => $handler,
                'method' => $method,
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        // 3. #[RequiresQuota('...')]
        if (isset($allAttrs['requiresquota'])) {
            $args = $allAttrs['requiresquota'][0];
            $quotaKey = CallEdgeCollector::argStringValue($args, 'quotaKey', 0, $scope)
                ?? CallEdgeCollector::argStringValue($args, 'key', 0, $scope);

            return [
                'kind' => 'tariff_quota',
                'key' => $quotaKey,
                'quota_key' => $quotaKey,
                'handler' => $handler,
                'method' => $method,
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        // 4. #[RequiresAppSeat('app:...')]
        if (isset($allAttrs['requiresappseat'])) {
            $args = $allAttrs['requiresappseat'][0];
            $appSlot = CallEdgeCollector::argStringValue($args, 'appSlot', 0, $scope)
                ?? CallEdgeCollector::argStringValue($args, 'slot', 0, $scope);

            return [
                'kind' => 'tariff_app_seat',
                'key' => $appSlot,
                'app_slot' => $appSlot,
                'requires_user_seat' => true,
                'handler' => $handler,
                'method' => $method,
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        // 5. Runtime calls to TariffGate / TariffGatePort
        $target = CallEdgeCollector::target($node, $scope);
        if ($target === null || ! $node instanceof Node\Expr\CallLike || $node->isFirstClassCallable()
            || preg_match('/(?:TariffGate(?:Port)?|tariff)::(?!class\b)[a-z_]+$/i', $target) !== 1) {
            return null;
        }

        $firstArg = $node->getArgs()[0]->value ?? null;
        $key = null;
        if ($firstArg instanceof Node\Scalar\String_) {
            $key = $firstArg->value;
        } elseif ($firstArg !== null) {
            $consts = $scope->getType($firstArg)->getConstantStrings();
            $key = $consts !== [] ? $consts[0]->getValue() : null;
        }

        return [
            'kind' => 'tariff_call',
            'key' => $key,
            'target' => $target,
            'handler' => $handler,
            'method' => $method,
            'owner' => $owner,
            'cell' => $cell,
            'line' => $node->getStartLine(),
        ];
    }
}
