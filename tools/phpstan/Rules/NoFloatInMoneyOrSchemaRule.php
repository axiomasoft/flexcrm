<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\FloatType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;

/**
 * Recursively forbids `float` in monetary, quota, tariff, billing, and schema DTOs
 * unless explicitly opted out with `x-non-monetary` (ADR-N22 / S02).
 *
 * @implements Rule<InClassNode>
 */
final class NoFloatInMoneyOrSchemaRule implements Rule
{
    public const string IDENTIFIER = 'flexcrm.money.floatForbidden';

    private const string TARGET_CLASS_REGEX = '/(?:Money|Price|Amount|Quota|Tariff|Billing|Invoice|Payment|Quote|Tax|Budget|Fee|Cost|Rate|Balance|Credit|Schema|McpInput|McpOutput|McpDto|Dto)\z/i';
    private const string TARGET_NS_REGEX = '/\\\\(?:Money|Tariff|Tariffs|Billing|Quotas?|Pricing|Schemas?|Mcp)(?:\\\\|$)/i';

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $classRef = $node->getClassReflection();
        if (! $this->isTargetDto($classRef, $node->getOriginalNode())) {
            return [];
        }

        if ($this->hasNonMonetaryMarker($classRef->getNativeReflection()->getDocComment() ?: '', $classRef->getAttributes())) {
            return [];
        }

        $errors = [];
        $nativeRef = $classRef->getNativeReflection();

        foreach ($nativeRef->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $propName = $property->getName();
            $propDoc = $property->getDocComment() ?: '';
            $propAttrs = $property->getAttributes();
            if ($this->hasNonMonetaryMarker($propDoc, $propAttrs)) {
                continue;
            }

            if (! $classRef->hasProperty($propName)) {
                continue;
            }

            $readableType = $classRef->getProperty($propName, $scope)->getReadableType();
            $seen = [$classRef->getName() => true];
            $floatPath = $this->findFloatPath($readableType, $scope, $seen, $propName);
            if ($floatPath !== null) {
                $errors[] = RuleErrorBuilder::message(sprintf(
                    'Float type is forbidden in money/quota/tariff/schema DTO %s::$%s (%s); use integer minor units, decimal string, or Brick\\Math without float.',
                    $classRef->getName(),
                    $propName,
                    $floatPath,
                ))
                    ->line($this->propertyLine($node->getOriginalNode(), $propName))
                    ->identifier(self::IDENTIFIER)
                    ->build();
            }
        }

        return $errors;
    }

    private function isTargetDto(ClassReflection $classRef, Node\Stmt\ClassLike $originalNode): bool
    {
        $fqcn = $classRef->getName();
        $parts = explode('\\', $fqcn);
        $shortName = (string) end($parts);

        if (preg_match(self::TARGET_CLASS_REGEX, $shortName) === 1) {
            return true;
        }
        if (preg_match(self::TARGET_NS_REGEX, $fqcn) === 1) {
            return true;
        }
        if ($classRef->implementsInterface('FlexCrm\\Sdk\\Operations\\JsonSchemaValueObject')) {
            return true;
        }

        foreach ($originalNode->attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                $attrShort = strtolower($attr->name->getLast());
                if (in_array($attrShort, ['exposemcp', 'mcptool', 'operation'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<object> $attributes
     */
    private function hasNonMonetaryMarker(string $docComment, array $attributes): bool
    {
        if (stripos($docComment, 'x-non-monetary') !== false) {
            return true;
        }

        foreach ($attributes as $attr) {
            if (method_exists($attr, 'getName')) {
                $name = strtolower((string) $attr->getName());
                if (str_contains($name, 'nonmonetary')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, true> $seen
     */
    private function findFloatPath(Type $type, Scope $scope, array &$seen, string $path): ?string
    {
        $found = null;

        TypeTraverser::map($type, function (Type $inner, callable $traverse) use ($scope, &$seen, $path, &$found): Type {
            if ($found !== null) {
                return $inner;
            }
            if ($inner instanceof FloatType) {
                $found = $path.' -> float';

                return $inner;
            }
            foreach ($inner->getObjectClassReflections() as $nestedClass) {
                $nestedName = $nestedClass->getName();
                if (isset($seen[$nestedName]) || $nestedClass->isBuiltIn()) {
                    continue;
                }
                $seen[$nestedName] = true;
                if ($this->hasNonMonetaryMarker($nestedClass->getNativeReflection()->getDocComment() ?: '', $nestedClass->getAttributes())) {
                    continue;
                }
                foreach ($nestedClass->getNativeReflection()->getProperties() as $nestedProp) {
                    if ($nestedProp->isStatic()) {
                        continue;
                    }
                    $nPropName = $nestedProp->getName();
                    if ($this->hasNonMonetaryMarker($nestedProp->getDocComment() ?: '', $nestedProp->getAttributes())) {
                        continue;
                    }
                    if (! $nestedClass->hasProperty($nPropName)) {
                        continue;
                    }
                    $nestedType = $nestedClass->getProperty($nPropName, $scope)->getReadableType();
                    $nestedHit = $this->findFloatPath($nestedType, $scope, $seen, $path.'.'.$nPropName);
                    if ($nestedHit !== null) {
                        $found = $nestedHit;

                        return $inner;
                    }
                }
            }

            return $traverse($inner);
        });

        return $found;
    }

    private function propertyLine(Node\Stmt\ClassLike $classNode, string $propName): int
    {
        foreach ($classNode->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Property) {
                foreach ($stmt->props as $prop) {
                    if ($prop->name->toString() === $propName) {
                        return $prop->getStartLine();
                    }
                }
            } elseif ($stmt instanceof Node\Stmt\ClassMethod && $stmt->name->toString() === '__construct') {
                foreach ($stmt->params as $param) {
                    if ($param->flags !== 0 && $param->var instanceof Node\Expr\Variable && $param->var->name === $propName) {
                        return $param->getStartLine();
                    }
                }
            }
        }

        return $classNode->getStartLine();
    }
}
