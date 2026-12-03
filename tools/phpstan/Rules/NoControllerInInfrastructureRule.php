<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans HTTP controllers, route registrars, FormRequests, and MCP tool contributors
 * inside `*\Infrastructure\*` layers.
 *
 * @implements Rule<Class_>
 */
final class NoControllerInInfrastructureRule implements Rule
{
    public const string IDENTIFIER = 'flexcrm.arch.controllerInInfrastructure';

    public function getNodeType(): string
    {
        return Class_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node->name === null) {
            return [];
        }

        $namespace = $scope->getNamespace() ?? '';
        $filePath = str_replace('\\', '/', $scope->getFile());

        $inInfrastructure = preg_match('/(?:^|\\\\)Infrastructure(?:\\\\|$)/', $namespace) === 1
            || preg_match('~/(?:src/)?Infrastructure/~', $filePath) === 1;

        if (! $inInfrastructure) {
            return [];
        }

        $shortName = $node->name->toString();
        $forbiddenByName = preg_match('/(?:Controller|RouteRegistrar|Routes|FormRequest|Mcp(?:Tool)?Contributor)\z/', $shortName) === 1
            || (str_ends_with($shortName, 'Route') && ! str_ends_with($shortName, 'Router'))
            || (str_ends_with($shortName, 'Request') && (
                preg_match('/\\\\Http(?:\\\\|$)/', $namespace) === 1
                || str_contains($filePath, '/Http/')
                || $this->extendsHttpRequest($node, $scope)
            ));

        $forbiddenByType = $this->extendsOrImplementsPresentationType($node, $scope);

        if (! $forbiddenByName && ! $forbiddenByType) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Presentation entry point "%s" must not reside in Infrastructure; move it to Presentation.',
                $shortName,
            ))
                ->line($node->getStartLine())
                ->identifier(self::IDENTIFIER)
                ->build(),
        ];
    }

    private function extendsHttpRequest(Class_ $node, Scope $scope): bool
    {
        if ($node->extends !== null) {
            $parent = $scope->resolveName($node->extends);
            if (in_array($parent, ['Illuminate\\Foundation\\Http\\FormRequest', 'Illuminate\\Http\\Request'], true)
                || str_ends_with($parent, '\\FormRequest')) {
                return true;
            }
        }

        $fqcn = $node->namespacedName?->toString();
        if ($fqcn !== null && $scope->getClassReflection() !== null) {
            $ref = $scope->getClassReflection();
            if ($ref->isSubclassOf('Illuminate\\Http\\Request')) {
                return true;
            }
        }

        return false;
    }

    private function extendsOrImplementsPresentationType(Class_ $node, Scope $scope): bool
    {
        if ($node->extends !== null) {
            $parent = $scope->resolveName($node->extends);
            if (in_array($parent, [
                'Illuminate\\Routing\\Controller',
                'Illuminate\\Foundation\\Http\\FormRequest',
                'Illuminate\\Http\\Request',
            ], true) || str_ends_with($parent, '\\Controller')) {
                return true;
            }
        }

        foreach ($node->implements as $iface) {
            $resolved = $scope->resolveName($iface);
            if (
                str_ends_with($resolved, '\\McpToolContributor')
                || $resolved === 'McpToolContributor'
                || str_ends_with($resolved, '\\McpContributor')
                || $resolved === 'McpContributor'
            ) {
                return true;
            }
        }

        return false;
    }
}
