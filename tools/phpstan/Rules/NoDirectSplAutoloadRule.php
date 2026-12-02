<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans direct `spl_autoload_register()` and `spl_autoload_unregister()` calls (ADR-N05).
 * All autoloading must be declared natively via Composer PSR-4 / path repositories.
 *
 * @implements Rule<FuncCall>
 */
final class NoDirectSplAutoloadRule implements Rule
{
    public const string IDENTIFIER = 'flexcrm.bootstrap.directSplAutoload';

    /** @var array<string, true> */
    private const array BANNED_FUNCTIONS = [
        'spl_autoload_register' => true,
        'spl_autoload_unregister' => true,
    ];

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $resolved = null;

        if ($node->name instanceof Name) {
            $resolved = strtolower(ltrim($scope->resolveName($node->name), '\\'));
            $short = strtolower($node->name->getLast());
            if (isset(self::BANNED_FUNCTIONS[$short])) {
                $resolved = $short;
            }
        } else {
            foreach ($scope->getType($node->name)->getConstantStrings() as $constString) {
                $candidate = strtolower(ltrim($constString->getValue(), '\\'));
                if (isset(self::BANNED_FUNCTIONS[$candidate])) {
                    $resolved = $candidate;
                    break;
                }
            }
        }

        if ($resolved === null || ! isset(self::BANNED_FUNCTIONS[$resolved])) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Direct %s() call is forbidden (ADR-N05); use Composer PSR-4 path repositories.',
                $resolved,
            ))
                ->line($node->getStartLine())
                ->identifier(self::IDENTIFIER)
                ->build(),
        ];
    }
}
