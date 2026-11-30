<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\InClassNode;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\FloatType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;

/** @implements Collector<Node, array<string, mixed>> */
final class McpToolBindingCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public static function forbidden(string $key): bool
    {
        return in_array(strtolower(str_replace('_', '', $key)),
            ['tenantid', 'accountid', 'companyid', 'actorid', 'activeroleid', 'scope', 'grants', 'hostscopehash'], true);
    }

    private function inspectType(Type $type, Scope $scope, array &$seen, array &$violations): void
    {
        TypeTraverser::map($type, function (Type $inner, callable $traverse) use ($scope, &$seen, &$violations): Type {
            if ($inner instanceof FloatType) {
                $violations[] = 'float';
            }
            foreach ($inner->getConstantArrays() as $shape) {
                foreach ($shape->getKeyTypes() as $key) {
                    foreach ($key->getConstantStrings() as $literal) {
                        if (self::forbidden($literal->getValue())) {
                            $violations[] = $literal->getValue();
                        }
                    }
                }
            }
            foreach ($inner->getObjectClassReflections() as $class) {
                $this->inspectClass($class, $scope, $seen, $violations);
            }
            return $traverse($inner);
        });
    }

    private function inspectClass(ClassReflection $class, Scope $scope, array &$seen, array &$violations): void
    {
        $name = $class->getName();
        if (isset($seen[$name])) {
            return;
        }
        $seen[$name] = true;
        foreach ($class->getNativeReflection()->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $key = $property->getName();
            if (self::forbidden($key)) {
                $violations[] = $key;
            }
            if ($class->hasProperty($key)) {
                $this->inspectType($class->getProperty($key, $scope)->getReadableType(), $scope, $seen, $violations);
            }
        }
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if (!$node instanceof InClassNode && !$node instanceof InClassMethodNode) {
            return null;
        }
        $class = $node->getClassReflection();
        $node = $node->getOriginalNode();
        $name = $node->name?->toString() ?? '';
        $attributes = CallEdgeCollector::attributes($node);
        $isTool = isset($attributes['mcptool']) || preg_match('/Mcp.*(?:Input|Dto|Tool)$/i', $name) === 1
            || ($class?->implementsInterface('FlexChassis\Kernel\Ports\McpToolPort') ?? false);
        if (!$isTool) {
            return null;
        }
        $seen = $issues = [];
        if ($class !== null && $node instanceof Node\Stmt\ClassLike) {
            $this->inspectClass($class, $scope, $seen, $issues);
        }
        if ($node instanceof Node\Stmt\ClassMethod) {
            foreach ($node->params as $parameter) {
                if ($parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name) && self::forbidden($parameter->var->name)) {
                    $issues[] = $parameter->var->name;
                }
                $this->inspectType($scope->getFunctionType($parameter->type, false, false), $scope, $seen, $issues);
            }
        }
        return ['symbol' => $class?->getName() ?? $name, 'tool' => CallEdgeCollector::attributeValue($attributes, 'mcptool'),
            'violations' => array_values(array_unique($issues)), 'line' => $node->getStartLine()];
    }
}
