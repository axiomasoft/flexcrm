<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeWire;
use FlexCrm\Tools\Lint\NamingLintRunner;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

final class PlatformSdkDeclarationsTest extends TestCase
{
    public function testCellDeclarationsMatchTheInstalledPlatformSdk(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $resolver = new NodeTraverser(new NameResolver());
        $finder = new NodeFinder();
        $references = $constants = $declarations = $cells = [];

        // Resolve grouped imports and aliases without booting any cell or loading its handlers.
        foreach (self::moduleSources() as $path => $source) {
            $ast = $resolver->traverse($parser->parse($source) ?? []);
            foreach ($finder->findInstanceOf($ast, Node\Name\FullyQualified::class) as $name) {
                if (str_starts_with($name->toString(), 'Flex\\Sdk\\')) {
                    $references[$name->toString()] ??= $path.':'.$name->getStartLine();
                }
            }
            foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $class) {
                $owner = (string) $class->namespacedName;
                foreach ($finder->findInstanceOf($class->getConstants(), Node\Const_::class) as $const) {
                    if ($const->value instanceof Node\Scalar\String_) {
                        $constants[$owner.'::'.$const->name] = $const->value->value;
                    }
                }
                foreach ($finder->findInstanceOf($class, Node\Attribute::class) as $attribute) {
                    if (str_starts_with($attribute->name->toString(), 'Flex\\Sdk\\Attributes\\')) {
                        $declarations[] = [$path.':'.$attribute->getStartLine(), $owner, $attribute];
                        $cells[explode('/', $path, 3)[1]] = true;
                    }
                }
            }
        }

        self::assertSame([], array_diff(NamingLintRunner::CANONICAL_CELLS, array_keys($cells)));
        foreach ($references as $type => $location) {
            self::assertTrue(class_exists($type) || interface_exists($type) || trait_exists($type), "$location missing $type");
        }

        // Resolve cross-module keys only after indexing every source, regardless of traversal order.
        $naming = new NamingLintRunner();
        foreach ($declarations as [$location, $owner, $attribute]) {
            try {
                $instance = self::instantiate($attribute, $owner, $constants);
            } catch (\Throwable $error) {
                self::fail("$location {$attribute->name}: ".$error->getMessage());
            }

            // Platform syntax is universal. CRM owns the naming and caller policies.
            if ($instance instanceof ExposeWire) {
                self::assertSame([], array_diff($instance->allowedCallers, NamingLintRunner::CANONICAL_CELLS), $location);
            } elseif ($instance instanceof ExposeMcp) {
                self::assertNull($naming->validateMcpToolName($instance->name), $location);
            }
        }
    }

    /** @param array<string, string> $constants */
    private static function instantiate(Node\Attribute $attribute, string $owner, array $constants): object
    {
        $evaluator = new ConstExprEvaluator(static function (Node\Expr $expr) use ($owner, $constants): mixed {
            if (! $expr instanceof Node\Expr\ClassConstFetch
                || ! $expr->class instanceof Node\Name || ! $expr->name instanceof Node\Identifier) {
                throw new \LogicException('Unsupported attribute expression '.$expr->getType());
            }
            $type = $expr->class->toString();
            $key = ($type === 'self' ? $owner : $type).'::'.$expr->name;
            if (str_starts_with($type, 'Flex\\Sdk\\Attributes\\')) {
                return constant($key);
            }

            return $constants[$key] ?? throw new \LogicException("Unknown attribute constant $key");
        });

        $args = [];
        foreach ($attribute->args as $arg) {
            $args[$arg->name?->toString() ?? count($args)] = $evaluator->evaluateDirectly($arg->value);
        }
        $type = $attribute->name->toString();

        return new $type(...$args);
    }

    /** @return \Generator<string, string> */
    private static function moduleSources(): \Generator
    {
        $root = dirname(__DIR__, 3);
        foreach (glob($root.'/modules/*/*/src', GLOB_ONLYDIR) ?: [] as $src) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                if (str_contains($source, 'Sdk') || str_contains($source, 'const ')) {
                    yield substr($file->getPathname(), strlen($root) + 1) => $source;
                }
            }
        }
    }
}
