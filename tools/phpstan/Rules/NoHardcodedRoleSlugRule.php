<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans hardcoded privileged role slugs (`company_owner`, `company_admin`, `super_admin`,
 * `account_owner`) outside classes/methods annotated with `#[RoleBootstrapSeeder]`.
 *
 * @implements Rule<String_>
 */
final class NoHardcodedRoleSlugRule implements Rule
{
    public const string IDENTIFIER = 'flexcrm.security.hardcodedRoleSlug';

    /** @var array<string, true> */
    private const array FORBIDDEN_ROLE_SLUGS = [
        'company_owner' => true,
        'company_admin' => true,
        'super_admin' => true,
        'account_owner' => true,
    ];

    public function getNodeType(): string
    {
        return String_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $value = strtolower(trim($node->value));
        if (! isset(self::FORBIDDEN_ROLE_SLUGS[$value])) {
            return [];
        }

        if ($this->isInsideRoleBootstrapSeeder($scope)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Hardcoded role slug "%s" is forbidden outside #[RoleBootstrapSeeder]; evaluate capabilities via AzGuard.',
                $node->value,
            ))
                ->line($node->getStartLine())
                ->identifier(self::IDENTIFIER)
                ->build(),
        ];
    }

    private function isInsideRoleBootstrapSeeder(Scope $scope): bool
    {
        $classRef = $scope->getClassReflection();
        if ($classRef !== null) {
            // Security denylist definitions that explicitly reject legacy role slugs
            if (in_array($classRef->getName(), [
                self::class,
                'FlexCrm\\Sdk\\Access\\RolePresetGrant',
            ], true)) {
                return true;
            }
            foreach ($classRef->getAttributes() as $attr) {
                if ($this->isSeederAttributeName($attr->getName())) {
                    return true;
                }
            }
            foreach ($classRef->getNativeReflection()->getAttributes() as $attr) {
                if ($this->isSeederAttributeName($attr->getName())) {
                    return true;
                }
            }
        }

        $funcRef = $scope->getFunction();
        if ($funcRef !== null) {
            foreach ($funcRef->getAttributes() as $attr) {
                if ($this->isSeederAttributeName($attr->getName())) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isSeederAttributeName(string $name): bool
    {
        $parts = explode('\\', ltrim($name, '\\'));

        return strtolower((string) end($parts)) === 'rolebootstrapseeder';
    }
}
