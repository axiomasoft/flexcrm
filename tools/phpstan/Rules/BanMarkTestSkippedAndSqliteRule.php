<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Enforces S18 and ADR-N35: bans `markTestSkipped()`, `markTestIncomplete()`,
 * `'sqlite'`, `':memory:'`, and `'pdo_sqlite'` inside test suites.
 *
 * @implements Rule<Node>
 */
final class BanMarkTestSkippedAndSqliteRule implements Rule
{
    public const string IDENTIFIER = 'flexcrm.testing.bannedSkipOrSqlite';

    /** @var array<string, true> */
    private const array BANNED_METHODS = [
        'marktestskipped' => true,
        'marktestincomplete' => true,
    ];

    private const string BANNED_SQLITE_PATTERN = '/(?:^|[^a-z0-9_])(?:pdo_sqlite|sqlite)(?:[^a-z0-9_]|$)|:memory:/i';

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $this->isTestContext($scope)) {
            return [];
        }

        if (($node instanceof MethodCall || $node instanceof StaticCall) && $node->name instanceof Identifier) {
            $methodLower = strtolower($node->name->toString());
            if (isset(self::BANNED_METHODS[$methodLower])) {
                return [
                    RuleErrorBuilder::message(sprintf(
                        '%s() is forbidden in tests (S18 / ADR-N35); fail loudly instead of skipping.',
                        $node->name->toString(),
                    ))
                        ->line($node->getStartLine())
                        ->identifier(self::IDENTIFIER)
                        ->build(),
                ];
            }
        }

        if ($node instanceof String_ && preg_match(self::BANNED_SQLITE_PATTERN, $node->value, $match) === 1) {
            return [
                RuleErrorBuilder::message(sprintf(
                    'SQLite / :memory: driver reference ("%s") is forbidden in tests (ADR-N35); use real PostgreSQL 19 fixtures.',
                    trim($match[0]),
                ))
                    ->line($node->getStartLine())
                    ->identifier(self::IDENTIFIER)
                    ->build(),
            ];
        }

        return [];
    }

    private function isTestContext(Scope $scope): bool
    {
        $filePath = str_replace('\\', '/', $scope->getFile());
        if (str_contains('/'.$filePath, '/tests/') || str_ends_with($filePath, 'Test.php')) {
            return true;
        }

        $classRef = $scope->getClassReflection();
        if ($classRef !== null && $classRef->isSubclassOf('PHPUnit\\Framework\\TestCase')) {
            return true;
        }

        return false;
    }
}
