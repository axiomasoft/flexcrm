<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use FlexCrm\Analysis\ForbidVerticalInheritanceAndCrossImportRule;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
if (is_file($repoRoot.'/tools/vendor/autoload.php')) {
    require_once $repoRoot.'/tools/vendor/autoload.php';
}
require_once $repoRoot.'/tools/phpstan/Rules/ForbidVerticalInheritanceAndCrossImportRule.php';

final class ForbidVerticalInheritanceRuleTest extends TestCase
{
    #[Test]
    public function acceptsPureRing1VerticalCompositionAndCleanCoreModules(): void
    {
        $rule = new ForbidVerticalInheritanceAndCrossImportRule();

        $cleanVertical = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Verticals\Hospitality\Domain;

            use FlexCrm\Sdk\Verticals\VerticalModule;

            final readonly class HospitalityPricingCalculator
            {
                public function calculateGrossMinor(int $netMinor, int $vatMinor): int
                {
                    return $netMinor + $vatMinor;
                }
            }
            PHP;

        self::assertSame(
            [],
            $rule->inspectSource('/virtual/modules/verticals/Hospitality/src/Domain/HospitalityPricingCalculator.php', $cleanVertical),
        );

        $cleanCore = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Application;

            final readonly class LinkDealEntityService
            {
                public function canonicalPrefix(): string
                {
                    return 'urn:flex:entity:';
                }
            }
            PHP;

        self::assertSame(
            [],
            $rule->inspectSource('/virtual/modules/crm/Sales/src/Application/LinkDealEntityService.php', $cleanCore),
        );
    }

    #[Test]
    public function rejectsPackmanExtendsAndCoreCnsLiterals(): void
    {
        $rule = new ForbidVerticalInheritanceAndCrossImportRule();

        // 1. Rejects `extends Packman\...` in `modules/verticals/**` as non-ignorable
        $extendsPackman = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Verticals\Construction\Domain;

            use Packman\Modules\Contracts\Definition\ModuleDefinition;

            final class BadVerticalModule extends ModuleDefinition {}
            PHP;

        $v1 = $rule->inspectSource('/virtual/modules/verticals/Construction/src/Domain/BadVerticalModule.php', $extendsPackman);
        self::assertNotEmpty($v1);
        self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_INHERITANCE, $v1[0]['identifier']);
        self::assertTrue($v1[0]['nonIgnorable']);

        // 2. Rejects cross-vertical import (`Hospitality -> Construction`) as non-ignorable
        $crossVertical = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Verticals\Hospitality\Application;

            use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;

            final readonly class BadCrossVerticalService {}
            PHP;

        $v2 = $rule->inspectSource('/virtual/modules/verticals/Hospitality/src/Application/BadCrossVerticalService.php', $crossVertical);
        self::assertNotEmpty($v2);
        self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_CROSS_IMPORT, $v2[0]['identifier']);
        self::assertTrue($v2[0]['nonIgnorable']);

        // 3. Rejects `'cns_object'`, `'vertical_object'`, `'vertical_record'`, `'cns.*'` (including compound/SQL strings) in `modules/crm/**`
        $coreCnsLiteral = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Application;

            final readonly class BadCoreService
            {
                public function leakedType(): string
                {
                    return 'SELECT * FROM vert_construction.cns_object WHERE kind = \'vertical_record\' AND perm = \'cns.*\'';
                }
            }
            PHP;

        $v3 = $rule->inspectSource('/virtual/modules/crm/Sales/src/Application/BadCoreService.php', $coreCnsLiteral);
        self::assertNotEmpty($v3);
        self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_CORE_LITERAL, $v3[0]['identifier']);
        self::assertTrue($v3[0]['nonIgnorable']);

        // 3b. Rejects `\FlexCrm\Verticals\*` FQCN references and GroupUse imports in core modules
        $coreFqcnRef = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Application;

            final readonly class BadCoreFqcnCaller
            {
                public function callVertical(): mixed
                {
                    return \FlexCrm\Verticals\Construction\Domain\Ks2Act::class;
                }
            }
            PHP;
        $v3b = $rule->inspectSource('/virtual/modules/crm/Sales/src/Application/BadCoreFqcnCaller.php', $coreFqcnRef);
        self::assertNotEmpty($v3b);
        self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_CROSS_IMPORT, $v3b[0]['identifier']);
        self::assertTrue($v3b[0]['nonIgnorable']);

        $groupCrossImport = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Verticals\Hospitality\Application;

            use FlexCrm\Verticals\Construction\Domain\{Ks2Act, SmetaEstimate};

            final readonly class BadGroupImportService {}
            PHP;
        $v2b = $rule->inspectSource('/virtual/modules/verticals/Hospitality/src/Application/BadGroupImportService.php', $groupCrossImport);
        self::assertCount(2, $v2b);
        self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_CROSS_IMPORT, $v2b[0]['identifier']);
        self::assertTrue($v2b[0]['nonIgnorable']);

        // 4. Rejects `float` in vertical domain calculations
        $floatCalc = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Verticals\Hospitality\Domain;

            final readonly class BadFolioMath
            {
                public function badRate(): float
                {
                    return 19.99;
                }
            }
            PHP;

        $v4 = $rule->inspectSource('/virtual/modules/verticals/Hospitality/src/Domain/BadFolioMath.php', $floatCalc);
        self::assertNotEmpty($v4);
        self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_VERTICAL_FLOAT, $v4[0]['identifier']);
        self::assertTrue($v4[0]['nonIgnorable']);

        // 5. Verify real `processNode()` execution across all 4 rule IDs asserting `canBeIgnored() === false`
        if (class_exists(\PHPStan\Rules\RuleErrorBuilder::class) && interface_exists(\PHPStan\Analyser\Scope::class)) {
            $verticalScope = $this->createStub(\PHPStan\Analyser\Scope::class);
            $verticalScope->method('getFile')->willReturn('/virtual/modules/verticals/Hospitality/src/Domain/BadVertical.php');
            $verticalScope->method('getNamespace')->willReturn('FlexCrm\\Verticals\\Hospitality\\Domain');
            $verticalScope->method('resolveName')->willReturnCallback(
                static fn (\PhpParser\Node\Name $n): string => $n->toString(),
            );

            $coreScope = $this->createStub(\PHPStan\Analyser\Scope::class);
            $coreScope->method('getFile')->willReturn('/virtual/modules/crm/Sales/src/Application/BadCoreService.php');
            $coreScope->method('getNamespace')->willReturn('FlexCrm\\Modules\\Sales\\Application');
            $coreScope->method('resolveName')->willReturnCallback(
                static fn (\PhpParser\Node\Name $n): string => $n->toString(),
            );

            if (class_exists(\PhpParser\ParserFactory::class)) {
                $parser = (new \PhpParser\ParserFactory())->createForNewestSupportedVersion();
                $traverser = static function (array $stmts) use (&$traverser): array {
                    $nodes = [];
                    foreach ($stmts as $stmt) {
                        $nodes[] = $stmt;
                        if ($stmt instanceof \PhpParser\Node) {
                            foreach ($stmt->getSubNodeNames() as $subName) {
                                $sub = $stmt->$subName;
                                if ($sub instanceof \PhpParser\Node) {
                                    $nodes = [...$nodes, ...$traverser([$sub])];
                                } elseif (is_array($sub)) {
                                    $nodes = [...$nodes, ...$traverser(array_filter($sub, static fn (mixed $v): bool => $v instanceof \PhpParser\Node))];
                                }
                            }
                        }
                    }

                    return $nodes;
                };

                $collectIds = static function (string $php, \PHPStan\Analyser\Scope $scope) use ($parser, $traverser, $rule): array {
                    $errors = [];
                    foreach ($traverser($parser->parse($php) ?? []) as $astNode) {
                        foreach ($rule->processNode($astNode, $scope) as $err) {
                            self::assertFalse(method_exists($err, 'canBeIgnored') && $err->canBeIgnored(), 'Every vertical barrier rule error must be ->nonIgnorable().');
                            $errors[] = $err->getIdentifier();
                        }
                    }

                    return $errors;
                };

                $ids1 = $collectIds(<<<'PHP'
                    <?php
                    final class BadExt extends \Packman\Modules\Contracts\Definition\ModuleDefinition {}
                    PHP, $verticalScope);
                self::assertContains(ForbidVerticalInheritanceAndCrossImportRule::ID_INHERITANCE, $ids1);

                $ids2 = $collectIds($groupCrossImport, $verticalScope);
                self::assertContains(ForbidVerticalInheritanceAndCrossImportRule::ID_CROSS_IMPORT, $ids2);

                $ids2Core = $collectIds($coreFqcnRef, $coreScope);
                self::assertContains(ForbidVerticalInheritanceAndCrossImportRule::ID_CROSS_IMPORT, $ids2Core);

                $ids3 = $collectIds($coreCnsLiteral, $coreScope);
                self::assertContains(ForbidVerticalInheritanceAndCrossImportRule::ID_CORE_LITERAL, $ids3);

                $ids4 = $collectIds($floatCalc, $verticalScope);
                self::assertContains(ForbidVerticalInheritanceAndCrossImportRule::ID_VERTICAL_FLOAT, $ids4);
            } else {
                // Direct PhpParser AST node invocation across all 4 rule IDs
                $extClass = new \PhpParser\Node\Stmt\Class_(
                    new \PhpParser\Node\Identifier('BadExt'),
                    ['extends' => new \PhpParser\Node\Name\FullyQualified('Packman\\Modules\\Contracts\\Definition\\ModuleDefinition')],
                    ['startLine' => 5],
                );
                $err1 = $rule->processNode($extClass, $verticalScope);
                self::assertCount(1, $err1);
                self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_INHERITANCE, $err1[0]->getIdentifier());
                self::assertFalse($err1[0]->canBeIgnored());

                $useStmt = new \PhpParser\Node\Stmt\Use_(
                    [new \PhpParser\Node\UseItem(new \PhpParser\Node\Name('FlexCrm\\Verticals\\Construction\\Domain\\Ks2Act'), null, 1, ['startLine' => 6])],
                    1,
                    ['startLine' => 6],
                );
                $err2 = $rule->processNode($useStmt, $verticalScope);
                self::assertCount(1, $err2);
                self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_CROSS_IMPORT, $err2[0]->getIdentifier());
                self::assertFalse($err2[0]->canBeIgnored());

                $groupUseStmt = new \PhpParser\Node\Stmt\GroupUse(
                    new \PhpParser\Node\Name('FlexCrm\\Verticals\\Construction\\Domain'),
                    [new \PhpParser\Node\UseItem(new \PhpParser\Node\Name('Ks2Act'), null, 1, ['startLine' => 7])],
                    1,
                    ['startLine' => 7],
                );
                $err2b = $rule->processNode($groupUseStmt, $verticalScope);
                self::assertCount(1, $err2b);
                self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_CROSS_IMPORT, $err2b[0]->getIdentifier());
                self::assertFalse($err2b[0]->canBeIgnored());

                $coreFqcn = new \PhpParser\Node\Expr\ClassConstFetch(
                    new \PhpParser\Node\Name\FullyQualified('FlexCrm\\Verticals\\Construction\\Domain\\Ks2Act'),
                    new \PhpParser\Node\Identifier('class'),
                    ['startLine' => 8],
                );
                $err2c = $rule->processNode($coreFqcn, $coreScope);
                self::assertCount(1, $err2c);
                self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_CROSS_IMPORT, $err2c[0]->getIdentifier());
                self::assertFalse($err2c[0]->canBeIgnored());

                $strNode = new \PhpParser\Node\Scalar\String_('SELECT * FROM vert_construction.cns_object WHERE id = 1', ['startLine' => 9]);
                $err3 = $rule->processNode($strNode, $coreScope);
                self::assertCount(1, $err3);
                self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_CORE_LITERAL, $err3[0]->getIdentifier());
                self::assertFalse($err3[0]->canBeIgnored());

                $floatMethod = new \PhpParser\Node\Stmt\ClassMethod(
                    new \PhpParser\Node\Identifier('badRate'),
                    ['returnType' => new \PhpParser\Node\Identifier('float', ['startLine' => 11])],
                    ['startLine' => 10],
                );
                $err4 = $rule->processNode($floatMethod, $verticalScope);
                self::assertCount(1, $err4);
                self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_VERTICAL_FLOAT, $err4[0]->getIdentifier());
                self::assertFalse($err4[0]->canBeIgnored());
            }
        }
    }
}
