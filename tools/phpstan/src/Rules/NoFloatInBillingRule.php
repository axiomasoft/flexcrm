<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

$noFloatInBillingRuleClass = implode('\\', ['FlexCrm', 'Analysis', 'NoFloatInBillingRule']);

if (class_exists($noFloatInBillingRuleClass, false) === false) {
    /**
     * Strictly forbids `float` type declarations, `Scalar\DNumber` (`Scalar\Float_`) literals,
     * `(float)` / `(double)` casts, and `floatval()` / `doubleval()` calls across all files
     * in `modules/central/Billing/src/` (`ADR-N22`, `E6.5` §3 Step 4).
     *
     * @implements Rule<Node>
     */
    final class NoFloatInBillingRule implements Rule
    {
        public const string IDENTIFIER = 'flexcrm.billing.noFloat';

        public function getNodeType(): string
        {
            return Node::class;
        }

        public function processNode(Node $node, Scope $scope): array
        {
            $normPath = str_replace('\\', '/', $scope->getFile());
            if (!str_contains($normPath, '/modules/central/Billing/src/')) {
                return [];
            }

            if ($node instanceof Node\Identifier && strtolower($node->name) === 'float') {
                return [
                    RuleErrorBuilder::message(
                        'Type `float` is strictly forbidden in `modules/central/Billing/src/`; use `Brick\\Math\\BigRational`, `Brick\\Math\\BigInteger`, or `int` minor units.',
                    )
                        ->line($node->getStartLine())
                        ->identifier(self::IDENTIFIER)
                        ->build(),
                ];
            }

            if ($node instanceof Node\Scalar\Float_) {
                return [
                    RuleErrorBuilder::message(
                        'Float literal (`Scalar\\DNumber`) is strictly forbidden in `modules/central/Billing/src/`; use exact `Brick\\Math\\BigRational` or integer minor units.',
                    )
                        ->line($node->getStartLine())
                        ->identifier(self::IDENTIFIER)
                        ->build(),
                ];
            }

            if ($node instanceof Node\Expr\Cast\Double) {
                return [
                    RuleErrorBuilder::message(
                        'Cast `(float)` / `(double)` is strictly forbidden in `modules/central/Billing/src/`.',
                    )
                        ->line($node->getStartLine())
                        ->identifier(self::IDENTIFIER)
                        ->build(),
                ];
            }

            if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
                $fnName = strtolower($node->name->getLast());
                if ($fnName === 'floatval' || $fnName === 'doubleval') {
                    return [
                        RuleErrorBuilder::message(sprintf(
                            'Function `%s()` is strictly forbidden in `modules/central/Billing/src/`.',
                            $fnName,
                        ))
                            ->line($node->getStartLine())
                            ->identifier(self::IDENTIFIER)
                            ->build(),
                    ];
                }
            }

            if ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Property || $node instanceof Node\Stmt\Function_) {
                $doc = $node->getDocComment()?->getText() ?? '';
                if ($doc !== '' && preg_match('/@(?:param|return|var|property(?:-read|-write)?|phpstan-type)\s+[^\n]*\b(?:float|double)\b/i', $doc) === 1) {
                    return [
                        RuleErrorBuilder::message(
                            'PHPDoc `float` / `double` type annotation is strictly forbidden in `modules/central/Billing/src/`.',
                        )
                            ->line($node->getStartLine())
                            ->identifier(self::IDENTIFIER)
                            ->build(),
                    ];
                }
            }

            return [];
        }
    }

    $aliasClass = implode('\\', ['FlexCrm', 'Analysis', 'Rules', 'NoFloatInBillingRule']);
    if (class_exists($aliasClass, false) === false) {
        class_alias(NoFloatInBillingRule::class, $aliasClass);
    }
}

return [];
