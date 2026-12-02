<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\FileNode;

/**
 * AST Collector #1: Call edges, transaction closure boundaries, after-commit exclusions,
 * and `file_seen` completeness markers using `ManifestPathResolver` longest-prefix matching.
 *
 * @implements Collector<Node, array<string, mixed>>
 */
final class CallEdgeCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public static function target(Node $node, Scope $scope): ?string
    {
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            return $node->name->toString();
        }
        if (($node instanceof Expr\StaticCall || $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall)
            && $node->name instanceof Node\Identifier) {
            $class = $node instanceof Expr\StaticCall && $node->class instanceof Node\Name
                ? $scope->resolveName($node->class)
                : ($node instanceof Expr\StaticCall ? '' : implode('|', $scope->getType($node->var)->getObjectClassNames()));
            if ($class === '' && ! $node instanceof Expr\StaticCall && $node->var instanceof Expr\PropertyFetch
                && $node->var->name instanceof Node\Identifier) {
                $class = $node->var->name->toString();
            }

            return $class.'::'.$node->name->toString();
        }

        return null;
    }

    public static function transaction(string $target): bool
    {
        return preg_match('/(?:^|\\\\)(?:DB|.*Connection(?:Interface)?)::transaction$|(?:^|\\\\)TenantSqlTransaction::run$/i', $target) === 1
            || str_ends_with(strtolower($target), '::transaction');
    }

    /**
     * @return array<string, list<Node\Arg>>
     */
    public static function attributes(Node $node): array
    {
        $attributes = [];
        /** @var list<Node\AttributeGroup> $groups */
        $groups = property_exists($node, 'attrGroups') && is_array($node->attrGroups) ? $node->attrGroups : [];
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                $names = explode('\\', $attribute->name->toString());
                $attributes[strtolower((string) end($names))] = $attribute->args;
            }
        }

        return $attributes;
    }

    /**
     * Returns all occurrences of repeatable attributes grouped by lowercased short name.
     *
     * @return array<string, list<list<Node\Arg>>>
     */
    public static function allAttributes(Node $node): array
    {
        $attributes = [];
        /** @var list<Node\AttributeGroup> $groups */
        $groups = property_exists($node, 'attrGroups') && is_array($node->attrGroups) ? $node->attrGroups : [];
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                $names = explode('\\', $attribute->name->toString());
                $attributes[strtolower((string) end($names))][] = $attribute->args;
            }
        }

        return $attributes;
    }

    /**
     * @param array<string, list<Node\Arg>> $attributes
     */
    public static function attributeValue(array $attributes, string $attribute): ?string
    {
        $args = $attributes[$attribute] ?? [];

        return self::argStringValue($args, null, 0);
    }

    /**
     * Extracts a string literal or class-constant string from named or positional attribute args.
     *
     * @param list<Node\Arg> $args
     */
    public static function argStringValue(array $args, ?string $namedArg, int $positionalIndex, ?Scope $scope = null): ?string
    {
        foreach ($args as $idx => $arg) {
            $matchesName = $namedArg !== null && $arg->name?->toString() === $namedArg;
            $matchesPos = $arg->name === null && $idx === $positionalIndex;
            if (! $matchesName && ! $matchesPos) {
                continue;
            }

            if ($arg->value instanceof Node\Scalar\String_) {
                return $arg->value->value;
            }
            if ($scope !== null) {
                $constants = $scope->getType($arg->value)->getConstantStrings();
                if ($constants !== []) {
                    return $constants[0]->getValue();
                }
            }
        }

        return null;
    }

    /**
     * Extracts a boolean literal from named or positional attribute args.
     *
     * @param list<Node\Arg> $args
     */
    public static function argBoolValue(array $args, ?string $namedArg, int $positionalIndex, bool $default = false): bool
    {
        foreach ($args as $idx => $arg) {
            $matchesName = $namedArg !== null && $arg->name?->toString() === $namedArg;
            $matchesPos = $arg->name === null && $idx === $positionalIndex;
            if (! $matchesName && ! $matchesPos) {
                continue;
            }

            if ($arg->value instanceof Expr\ConstFetch) {
                $lower = strtolower($arg->value->name->toString());
                if ($lower === 'true') {
                    return true;
                }
                if ($lower === 'false') {
                    return false;
                }
            }
        }

        return $default;
    }

    public static function owner(Scope $scope): ?string
    {
        return ManifestPathResolver::default()->resolveOwnerByPath($scope->getFile());
    }

    public static function explicitOwner(Scope $scope): ?string
    {
        return ManifestPathResolver::default()->resolveExplicitOwnerByPath($scope->getFile());
    }

    public static function cell(Scope $scope): ?string
    {
        return ManifestPathResolver::default()->resolveCellByPath($scope->getFile());
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $owner = self::owner($scope);
        $cell = self::cell($scope);

        // Emit deterministic file_seen marker for every analyzed file (even without class definitions)
        /** @phpstan-ignore phpstanApi.instanceofAssumption */
        if ($node instanceof FileNode) {
            return [
                'kind' => 'file_seen',
                'owner' => self::explicitOwner($scope),
                'cell' => $cell,
                'line' => 1,
            ];
        }

        if ($node instanceof Node\Stmt\ClassLike && $node->name !== null) {
            return [
                'kind' => 'symbol',
                'symbol' => $node->namespacedName?->toString() ?? $node->name->toString(),
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        $target = self::target($node, $scope);
        if ($target === null || ! $node instanceof Expr\CallLike || $node->isFirstClassCallable()) {
            return null;
        }

        $caller = $scope->getClassReflection()?->getName();
        $fact = [
            'kind' => 'call',
            'caller' => $caller,
            'target' => $target,
            'owner' => $owner,
            'cell' => $cell,
            'line' => $node->getStartLine(),
            'inside_tx_closure' => false,
        ];

        if (! self::transaction($target)) {
            return $fact;
        }

        $edges = $ranges = [];
        foreach ($node->getArgs() as $arg) {
            if (! $arg->value instanceof Expr\Closure && ! $arg->value instanceof Expr\ArrowFunction) {
                continue;
            }
            $ranges[] = [$arg->value->getStartFilePos(), $arg->value->getEndFilePos()];
            $deferred = [];
            $calls = (new NodeFinder())->find($arg->value, static fn (Node $child): bool => $child instanceof Expr\CallLike);
            foreach ($calls as $call) {
                if (! $call instanceof Expr\CallLike || $call->isFirstClassCallable()) {
                    continue;
                }
                $called = self::target($call, $scope);
                if ($called !== null && str_ends_with(strtolower($called), '::aftercommit')) {
                    foreach ($call->getArgs() as $callback) {
                        if ($callback->value instanceof Expr\Closure || $callback->value instanceof Expr\ArrowFunction) {
                            $deferred[] = [$callback->value->getStartFilePos(), $callback->value->getEndFilePos()];
                        }
                    }
                }
            }
            foreach ($calls as $call) {
                if (! $call instanceof Expr\CallLike || $call->isFirstClassCallable()) {
                    continue;
                }
                if (array_filter($deferred, static fn (array $range): bool => $call->getStartFilePos() >= $range[0] && $call->getEndFilePos() <= $range[1]) !== []) {
                    continue;
                }
                $edge = self::target($call, $scope);
                if ($edge !== null) {
                    $edges[] = [
                        'target' => $edge,
                        'line' => $call->getStartLine(),
                        'inside_tx_closure' => true,
                        'owner' => $owner,
                    ];
                }
            }
        }

        return array_merge($fact, [
            'kind' => 'transaction',
            'transaction_edges' => $edges,
            'unresolved_callback' => $ranges === [],
        ]);
    }
}
