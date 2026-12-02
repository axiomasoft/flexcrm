<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Enforces ADR-N20 / ADR-N21: every Action/Query/Controller/Handler entrypoint inside
 * `FlexCrm\Verticals\*` must declare `#[RequiresAppSeat]` or
 * `#[RequiresEntitlement(appSlot: 'app:<slug>', requiresUserSeat: true)]`.
 *
 * @implements Rule<Class_>
 */
final class RequireAppSeatOnVerticalEntrypointRule implements Rule
{
    public const string IDENTIFIER = 'flexcrm.vertical.missingAppSeat';

    public function getNodeType(): string
    {
        return Class_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node->name === null || $node->isAbstract()) {
            return [];
        }

        $namespace = $scope->getNamespace() ?? '';
        $filePath = str_replace('\\', '/', $scope->getFile());

        $isVertical = str_starts_with($namespace, 'FlexCrm\\Verticals\\')
            || str_contains($filePath, '/modules/verticals/');

        if (! $isVertical) {
            return [];
        }

        $shortName = $node->name->toString();
        if (! $this->isVerticalEntrypoint($node, $shortName)) {
            return [];
        }

        if ($this->hasAppSeatGuard($node)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Vertical entrypoint "%s" must declare #[RequiresAppSeat] or #[RequiresEntitlement(appSlot: ..., requiresUserSeat: true)].',
                $namespace !== '' ? $namespace.'\\'.$shortName : $shortName,
            ))
                ->line($node->getStartLine())
                ->identifier(self::IDENTIFIER)
                ->build(),
        ];
    }

    private function isVerticalEntrypoint(Class_ $node, string $shortName): bool
    {
        if (preg_match('/(?:Action|Query|Controller|McpTool)\z/', $shortName) === 1) {
            return true;
        }

        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                $attrName = strtolower($attr->name->getLast());
                if (in_array($attrName, ['operation', 'exposerest', 'exposewire', 'exposemcp', 'wirehandler', 'mcptool'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasAppSeatGuard(Class_ $node): bool
    {
        if ($this->attributeGroupsHaveAppSeat($node->attrGroups)) {
            return true;
        }

        foreach ($node->getMethods() as $method) {
            if (in_array(strtolower($method->name->toString()), ['execute', '__invoke', 'handle'], true)) {
                if ($this->attributeGroupsHaveAppSeat($method->attrGroups)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<Node\AttributeGroup> $attrGroups
     */
    private function attributeGroupsHaveAppSeat(array $attrGroups): bool
    {
        foreach ($attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                $attrShort = strtolower($attr->name->getLast());
                if ($attrShort === 'requiresappseat') {
                    return true;
                }
                if ($attrShort === 'requiresentitlement') {
                    if ($this->entitlementAttributeEnforcesUserSeat($attr->args)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<Node\Arg> $args
     */
    private function entitlementAttributeEnforcesUserSeat(array $args): bool
    {
        $appSlotPresent = false;
        $requiresUserSeat = false;

        foreach ($args as $position => $arg) {
            $argName = $arg->name?->toString();
            if ($argName === 'appSlot' || ($argName === null && $position === 2)) {
                if ($arg->value instanceof String_ && trim($arg->value->value) !== '') {
                    $appSlotPresent = true;
                } elseif (! ($arg->value instanceof ConstFetch && strtolower($arg->value->name->toString()) === 'null')) {
                    // Class constant or non-null expression for appSlot
                    $appSlotPresent = true;
                }
            }
            if ($argName === 'requiresUserSeat' || ($argName === null && $position === 3)) {
                if ($arg->value instanceof ConstFetch && strtolower($arg->value->name->toString()) === 'true') {
                    $requiresUserSeat = true;
                }
            }
        }

        return $appSlotPresent && $requiresUserSeat;
    }
}
