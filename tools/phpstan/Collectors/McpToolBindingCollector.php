<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\InClassNode;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\FloatType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;

/**
 * AST Collector #4: Collects `#[ExposeMcp]`, `#[McpTool]`, `OperationDescriptor`,
 * `McpToolPort`, and MCP DTOs; computes deterministic RFC 8785 JCS SHA-256 `contract_hash`;
 * recursively checks boundary fields and forbidden float types for W9 1:1 parity against
 * `contracts/<cell>/mcp-tools.json`.
 *
 * @implements Collector<Node, array<string, mixed>>
 */
final class McpToolBindingCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public static function forbidden(string $key): bool
    {
        return in_array(
            strtolower(str_replace('_', '', $key)),
            ['tenantid', 'accountid', 'companyid', 'actorid', 'activeroleid', 'scope', 'grants', 'hostscopehash'],
            true,
        );
    }

    /**
     * @param array<string, true> $seen
     * @param list<string> $violations
     */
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

    /**
     * @param array<string, true> $seen
     * @param list<string> $violations
     * @return array<string, string>
     */
    private function inspectClass(ClassReflection $class, Scope $scope, array &$seen, array &$violations): array
    {
        $name = $class->getName();
        if (isset($seen[$name])) {
            return [];
        }
        $seen[$name] = true;
        $schemaProps = [];

        foreach ($class->getNativeReflection()->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $key = $property->getName();
            if (self::forbidden($key)) {
                $violations[] = $key;
            }
            if ($class->hasProperty($key)) {
                $type = $class->getProperty($key, $scope)->getReadableType();
                $schemaProps[$key] = $type->describe(VerbosityLevel::typeOnly());
                $this->inspectType($type, $scope, $seen, $violations);
            }
        }

        ksort($schemaProps, SORT_STRING);

        return $schemaProps;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        /** @phpstan-ignore phpstanApi.instanceofAssumption, phpstanApi.instanceofAssumption */
        if (! $node instanceof InClassNode && ! $node instanceof InClassMethodNode) {
            return null;
        }

        $class = $node->getClassReflection();
        $orig = $node->getOriginalNode();
        $name = $orig->name?->toString() ?? '';
        $attributes = CallEdgeCollector::attributes($orig);

        $hasExposeMcp = isset($attributes['exposemcp']);
        $hasMcpTool = isset($attributes['mcptool']);
        $isDescriptor = $orig instanceof Node\Stmt\ClassLike
            && ($class->isSubclassOf('FlexCrm\\Sdk\\Operations\\OperationDescriptor') || str_ends_with($name, 'OperationDescriptor'));

        $isTool = $hasExposeMcp
            || $hasMcpTool
            || $isDescriptor
            || preg_match('/Mcp.*(?:Input|Dto|Tool)$/i', $name) === 1
            || $class->implementsInterface('FlexChassis\\Kernel\\Ports\\McpToolPort');

        if (! $isTool) {
            return null;
        }

        $seen = [];
        $issues = [];
        $schemaProps = [];

        if ($orig instanceof Node\Stmt\ClassLike) {
            $schemaProps = $this->inspectClass($class, $scope, $seen, $issues);
        }

        if ($orig instanceof Node\Stmt\ClassMethod) {
            foreach ($orig->params as $parameter) {
                if ($parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name)) {
                    $paramName = $parameter->var->name;
                    if (self::forbidden($paramName)) {
                        $issues[] = $paramName;
                    }
                    $paramType = $scope->getFunctionType($parameter->type, false, false);
                    $schemaProps[$paramName] = $paramType->describe(VerbosityLevel::typeOnly());
                    $this->inspectType($paramType, $scope, $seen, $issues);
                }
            }
        }

        $toolName = null;
        $annotations = [];
        if ($hasExposeMcp) {
            $args = $attributes['exposemcp'];
            $toolName = CallEdgeCollector::argStringValue($args, 'name', 0, $scope);
            $annotations = [
                'readOnlyHint' => CallEdgeCollector::argBoolValue($args, 'readOnlyHint', 2, false),
                'destructiveHint' => CallEdgeCollector::argBoolValue($args, 'destructiveHint', 3, false),
                'idempotentHint' => CallEdgeCollector::argBoolValue($args, 'idempotentHint', 4, false),
                'openWorldHint' => CallEdgeCollector::argBoolValue($args, 'openWorldHint', 5, false),
            ];
        } elseif ($hasMcpTool) {
            $toolName = CallEdgeCollector::argStringValue($attributes['mcptool'], 'name', 0, $scope);
        }

        $contractPayload = [
            'symbol' => $class->getName(),
            'tool' => $toolName,
            'annotations' => $annotations,
            'properties' => $schemaProps,
        ];
        $contractHash = $this->computeJcsSha256($contractPayload);

        return [
            'kind' => 'mcp_tool_binding',
            'symbol' => $class->getName(),
            'tool' => $toolName,
            'annotations' => $annotations,
            'contract_hash' => $contractHash,
            'violations' => array_values(array_unique($issues)),
            'owner' => CallEdgeCollector::owner($scope),
            'cell' => CallEdgeCollector::cell($scope),
            'line' => $orig->getStartLine(),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function computeJcsSha256(array $payload): string
    {
        if (class_exists(JcsCanonicalizer::class)) {
            return hash('sha256', (new JcsCanonicalizer())->canonicalizeValue($payload));
        }

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
