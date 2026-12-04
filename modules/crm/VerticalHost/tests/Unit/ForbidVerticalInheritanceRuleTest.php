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

        // 3. Rejects `'cns_object'`, `'vertical_object'`, `'vertical_record'`, `'cns.*'` in `modules/crm/**`
        $coreCnsLiteral = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Application;

            final readonly class BadCoreService
            {
                public function leakedType(): string
                {
                    return 'cns_object';
                }
            }
            PHP;

        $v3 = $rule->inspectSource('/virtual/modules/crm/Sales/src/Application/BadCoreService.php', $coreCnsLiteral);
        self::assertNotEmpty($v3);
        self::assertSame(ForbidVerticalInheritanceAndCrossImportRule::ID_CORE_LITERAL, $v3[0]['identifier']);
        self::assertTrue($v3[0]['nonIgnorable']);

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

        // Verify PHPStan RuleErrorBuilder->nonIgnorable() directly when PHPStan AST classes are loaded
        if (class_exists(\PHPStan\Rules\RuleErrorBuilder::class) && class_exists(\PhpParser\Node\Scalar\String_::class) && interface_exists(\PHPStan\Analyser\Scope::class)) {
            $scopeStub = $this->createStub(\PHPStan\Analyser\Scope::class);
            $scopeStub->method('getFile')->willReturn('/virtual/modules/crm/Sales/src/Application/BadCoreService.php');
            $scopeStub->method('getNamespace')->willReturn('FlexCrm\\Modules\\Sales\\Application');

            $strNode = new \PhpParser\Node\Scalar\String_('cns_object', ['startLine' => 9]);
            $stanErrors = $rule->processNode($strNode, $scopeStub);
            self::assertCount(1, $stanErrors);
            self::assertFalse($stanErrors[0]->canBeIgnored(), 'Rule error must be marked ->nonIgnorable().');
        }
    }
}
