<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Enforces S17 (Ring 0 neutral chassis purity): forbids product literals and FlexCRM
 * module/vertical imports anywhere in `packages/{kernel,wire,outbox,runtime,testing}/src/`.
 *
 * Scans strings, identifiers, namespace imports, interpolated fragments, doc comments, and SQL.
 *
 * @implements Rule<FileNode>
 */
final class NoS17BusinessLiteralsInPackagesRule implements Rule
{
    public const string IDENTIFIER = 'flexcrm.s17.businessLiteralInChassis';

    private const string NEUTRAL_PACKAGE_PATH_PATTERN = '~(?:^|/)packages/(?:kernel|wire|outbox|runtime|testing)/src/~';

    private const string FORBIDDEN_LITERAL_PATTERN = '/(?<![A-Za-z0-9_])(?:flexcrm|company_id|vaulter|comms|cns|aifina|tariffler|billium|commerz|azguard|edufy|school_id)(?![A-Za-z0-9_])|(?<![A-Za-z0-9_])(?:crm_|msg_|feed_)|FlexCrm\\\\(?:Modules|Verticals)\\\\/i';

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $filePath = str_replace('\\', '/', $scope->getFile());

        if (preg_match(self::NEUTRAL_PACKAGE_PATH_PATTERN, $filePath) !== 1) {
            return [];
        }

        if (! is_file($scope->getFile()) || ! is_readable($scope->getFile())) {
            return [];
        }

        $content = file_get_contents($scope->getFile());
        if (! is_string($content) || $content === '') {
            return [];
        }

        $errors = [];
        $lines = preg_split('/\R/', $content) ?: [];

        foreach ($lines as $index => $lineText) {
            if (preg_match_all(self::FORBIDDEN_LITERAL_PATTERN, $lineText, $matches) > 0) {
                $found = array_values(array_unique($matches[0]));
                $errors[] = RuleErrorBuilder::message(sprintf(
                    'S17 violation in neutral Ring-0 chassis package: forbidden business literal/import "%s".',
                    implode('", "', $found),
                ))
                    ->line($index + 1)
                    ->identifier(self::IDENTIFIER)
                    ->build();
            }
        }

        return $errors;
    }
}
