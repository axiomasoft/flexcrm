<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans named classes, interfaces, traits, and enums in the global namespace.
 * Anonymous classes (such as Laravel anonymous migrations) remain permitted.
 *
 * @implements Rule<ClassLike>
 */
final class NoGlobalNamespaceClassRule implements Rule
{
    public const string IDENTIFIER = 'flexcrm.arch.globalNamespaceClass';

    public function getNodeType(): string
    {
        return ClassLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        // Anonymous classes (including Laravel anonymous migrations & PHPStan AnonymousClassNode) are allowed
        if ($node instanceof Class_ && ($node->name === null || $node->isAnonymous())) {
            return [];
        }

        if ($node->name === null || str_starts_with($node->name->toString(), 'AnonymousClass')) {
            return [];
        }

        $namespace = $scope->getNamespace();
        if ($namespace !== null) {
            return [];
        }

        $namespaced = $node->namespacedName?->toString() ?? $node->name->toString();
        if (str_contains($namespaced, '\\')) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Named type "%s" must declare an explicit PSR-4 namespace; global-namespace declarations are forbidden.',
                $node->name->toString(),
            ))
                ->line($node->getStartLine())
                ->identifier(self::IDENTIFIER)
                ->build(),
        ];
    }
}
