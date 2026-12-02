<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Reflection\ReflectionProvider;

/**
 * AST Collector #8: Tracks DI container port bindings (`bind`, `bindIf`, `singleton`,
 * `singletonIf`, `scoped`, `scopedIf`, `instance`, `alias`), resolves factory closures,
 * verifies that module `M`'s contract is bound strictly within `M` (or host composition root),
 * and checks `singleton()` bindings for mutable request/tenant-scoped state.
 *
 * @implements Collector<Expr\MethodCall, array<string, mixed>>
 */
final class ContainerPortBindingCollector implements Collector
{
    /** @var array<string, true> */
    private const array MUTABLE_REQUEST_STATE_HINTS = [
        'tenantid' => true,
        'accountid' => true,
        'companyid' => true,
        'actorid' => true,
        'actoruserid' => true,
        'activeroleid' => true,
        'request' => true,
        'currentrequest' => true,
        'context' => true,
        'scopecontext' => true,
        'session' => true,
        'user' => true,
        'currentuser' => true,
    ];

    public function __construct(private ?ReflectionProvider $reflectionProvider = null)
    {
    }

    public function getNodeType(): string
    {
        return Expr\MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $target = CallEdgeCollector::target($node, $scope);
        if ($node->isFirstClassCallable() || preg_match('/::(bind|bindIf|singleton|singletonIf|scoped|scopedIf|instance|alias)$/i', $target ?? '', $match) !== 1) {
            return null;
        }

        $lifetime = strtolower($match[1]);
        $args = $node->getArgs();
        if (! isset($args[0])) {
            return null;
        }

        $port = $this->resolveClassArg($args[0]->value, $scope);
        if ($port === null) {
            return null;
        }

        $implementation = isset($args[1]) ? $this->resolveImplementationArg($args[1]->value, $scope) : $port;
        $implReflections = isset($args[1]) ? $this->resolveImplementationReflections($args[1]->value, $scope) : [];
        $resolver = ManifestPathResolver::default();
        $bindingOwner = $resolver->resolveExplicitOwnerByPath($scope->getFile());
        $bindingModule = $resolver->resolveOwnerByPath($scope->getFile());
        $portModule = $resolver->resolveModuleByClass($port)['id'] ?? null;
        $implModule = $implementation !== null ? ($resolver->resolveModuleByClass($implementation)['id'] ?? null) : null;

        $foreignBinding = $portModule !== null
            && $bindingModule !== null
            && $portModule !== $bindingModule;

        $mutableStateProps = [];
        if (in_array($lifetime, ['singleton', 'singletonif', 'instance'], true) && $implementation !== null) {
            $mutableStateProps = $this->detectMutableRequestState($implementation, $implReflections, $scope->getFile());
        }

        return [
            'kind' => 'container_port_binding',
            'port' => $port,
            'implementation' => $implementation,
            'lifetime' => $lifetime,
            'binding' => $implementation === null
                ? 'unresolved'
                : (preg_match('/(?:^|\\\\)Unavailable/i', $implementation) === 1 ? 'unavailable' : 'live'),
            'binding_owner' => $bindingOwner,
            'port_owner' => $portModule,
            'impl_owner' => $implModule,
            'foreign_module_binding' => $foreignBinding,
            'mutable_request_state' => $mutableStateProps !== [],
            'mutable_state_properties' => $mutableStateProps,
            'owner' => $bindingModule,
            'cell' => CallEdgeCollector::cell($scope),
            'line' => $node->getStartLine(),
        ];
    }

    private function resolveClassArg(Expr $expr, Scope $scope): ?string
    {
        if ($expr instanceof Node\Scalar\String_) {
            return ltrim($expr->value, '\\');
        }
        if ($expr instanceof Expr\ClassConstFetch && $expr->class instanceof Node\Name) {
            return ltrim($scope->resolveName($expr->class), '\\');
        }
        $consts = $scope->getType($expr)->getConstantStrings();
        if ($consts !== []) {
            return ltrim($consts[0]->getValue(), '\\');
        }

        return null;
    }

    private function resolveImplementationArg(Expr $expr, Scope $scope): ?string
    {
        $direct = $this->resolveClassArg($expr, $scope);
        if ($direct !== null) {
            return $direct;
        }

        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            return ltrim($scope->resolveName($expr->class), '\\');
        }

        // Resolve factory closure `fn () => new Impl(...)` or `function () { return new Impl(...); }` or `$app->make(Impl::class)`
        if ($expr instanceof Expr\ArrowFunction) {
            return $this->resolveFactoryReturnExpr($expr->expr, $scope);
        }

        if ($expr instanceof Expr\Closure) {
            $returns = (new NodeFinder())->findInstanceOf($expr->stmts, Node\Stmt\Return_::class);
            foreach ($returns as $ret) {
                if ($ret->expr !== null) {
                    $found = $this->resolveFactoryReturnExpr($ret->expr, $scope);
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
        }

        $objectClasses = $scope->getType($expr)->getObjectClassNames();
        if ($objectClasses !== [] && $objectClasses[0] !== 'Closure') {
            return ltrim($objectClasses[0], '\\');
        }

        return null;
    }

    private function resolveFactoryReturnExpr(Expr $expr, Scope $scope): ?string
    {
        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            return ltrim($scope->resolveName($expr->class), '\\');
        }
        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier
            && in_array(strtolower($expr->name->toString()), ['make', 'get'], true)
            && ! $expr->isFirstClassCallable()) {
            $arg0 = $expr->getArgs()[0]->value ?? null;
            if ($arg0 !== null) {
                return $this->resolveClassArg($arg0, $scope);
            }
        }

        $classes = $scope->getType($expr)->getObjectClassNames();
        if ($classes !== []) {
            return ltrim($classes[0], '\\');
        }

        return null;
    }

    /**
     * Resolves PHPStan ClassReflections for the bound implementation expression
     * (including `new Impl()`, factory closures, and typed objects).
     *
     * @return list<\PHPStan\Reflection\ClassReflection>
     */
    private function resolveImplementationReflections(Expr $expr, Scope $scope): array
    {
        if ($expr instanceof Expr\ArrowFunction) {
            return $scope->getType($expr->expr)->getObjectClassReflections();
        }
        if ($expr instanceof Expr\Closure) {
            $returns = (new NodeFinder())->findInstanceOf($expr->stmts, Node\Stmt\Return_::class);
            foreach ($returns as $ret) {
                if ($ret->expr !== null) {
                    $refs = $scope->getType($ret->expr)->getObjectClassReflections();
                    if ($refs !== []) {
                        return $refs;
                    }
                }
            }
        }
        if ($expr instanceof Expr\New_) {
            return $scope->getType($expr)->getObjectClassReflections();
        }

        return array_values(array_filter(
            $scope->getType($expr)->getObjectClassReflections(),
            static fn (\PHPStan\Reflection\ClassReflection $r): bool => $r->getName() !== 'Closure',
        ));
    }

    /**
     * Checks a singleton implementation class for non-readonly, non-static properties whose
     * names indicate mutable per-request or per-tenant state.
     *
     * @param list<\PHPStan\Reflection\ClassReflection> $resolvedReflections
     * @return list<string>
     */
    private function detectMutableRequestState(string $fqcn, array $resolvedReflections = [], ?string $currentFile = null): array
    {
        $classRef = $resolvedReflections[0] ?? null;
        if ($classRef === null && $this->reflectionProvider !== null && $this->reflectionProvider->hasClass($fqcn)) {
            $classRef = $this->reflectionProvider->getClass($fqcn);
        }

        if ($classRef !== null) {
            $native = $classRef->getNativeReflection();
            if ($native->isInterface() || $native->isReadOnly()) {
                return [];
            }

            $mutable = [];
            foreach ($native->getProperties() as $prop) {
                if ($prop->isStatic() || $prop->isReadOnly()) {
                    continue;
                }
                $normalized = strtolower(str_replace('_', '', $prop->getName()));
                if (isset(self::MUTABLE_REQUEST_STATE_HINTS[$normalized])) {
                    $mutable[] = $prop->getName();
                }
            }

            return $mutable;
        }

        // Fallback: inspect class declaration in the same file via AST when not registered in Composer autoload
        if ($currentFile !== null && is_file($currentFile) && is_readable($currentFile)) {
            $parts = explode('\\', ltrim($fqcn, '\\'));
            $shortName = (string) end($parts);
            $source = (string) file_get_contents($currentFile);
            $parser = (new \PhpParser\ParserFactory())->createForHostVersion();
            try {
                $ast = $parser->parse($source) ?? [];
            } catch (\PhpParser\Error) {
                return [];
            }

            /** @var list<Node\Stmt\Class_> $classes */
            $classes = (new NodeFinder())->findInstanceOf($ast, Node\Stmt\Class_::class);
            foreach ($classes as $cls) {
                if ($cls->name?->toString() !== $shortName || $cls->isReadonly()) {
                    continue;
                }
                $mutable = [];
                foreach ($cls->getProperties() as $propStmt) {
                    if ($propStmt->isStatic() || $propStmt->isReadonly()) {
                        continue;
                    }
                    foreach ($propStmt->props as $p) {
                        $pName = $p->name->toString();
                        $normalized = strtolower(str_replace('_', '', $pName));
                        if (isset(self::MUTABLE_REQUEST_STATE_HINTS[$normalized])) {
                            $mutable[] = $pName;
                        }
                    }
                }

                return $mutable;
            }
        }

        return [];
    }
}
