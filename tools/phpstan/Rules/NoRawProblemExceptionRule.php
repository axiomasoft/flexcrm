<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use FlexChassis\Kernel\Problem\DomainProblem;
use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Enforces ADR-N04: every `*Problem` class must extend `FlexChassis\Kernel\Problem\DomainProblem`.
 *
 * @implements Rule<Class_>
 */
final class NoRawProblemExceptionRule implements Rule
{
    public const string IDENTIFIER = 'flexcrm.arch.rawProblemException';

    public function getNodeType(): string
    {
        return Class_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node->name === null) {
            return [];
        }

        $shortName = $node->name->toString();
        if (! str_ends_with($shortName, 'Problem')) {
            return [];
        }

        $namespace = $scope->getNamespace();
        $fqcn = $namespace !== null ? $namespace.'\\'.$shortName : $shortName;

        if ($fqcn === DomainProblem::class) {
            return [];
        }

        // Check direct AST parent first
        if ($node->extends !== null) {
            $parentFqcn = $scope->resolveName($node->extends);
            if ($parentFqcn === DomainProblem::class) {
                return [];
            }
        }

        // Check full inheritance chain via PHPStan class reflection when available
        $classRef = $scope->getClassReflection();
        if ($classRef !== null && $classRef->getName() === $fqcn && $classRef->isSubclassOf(DomainProblem::class)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Problem class "%s" must extend %s (ADR-N04).',
                $fqcn,
                DomainProblem::class,
            ))
                ->line($node->getStartLine())
                ->identifier(self::IDENTIFIER)
                ->build(),
        ];
    }
}
