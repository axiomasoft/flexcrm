<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use FilesystemIterator;
use FlexCrm\Analysis\BanMarkTestSkippedAndSqliteRule;
use FlexCrm\Analysis\NoControllerInInfrastructureRule;
use FlexCrm\Analysis\NoDirectSplAutoloadRule;
use FlexCrm\Analysis\NoFloatInMoneyOrSchemaRule;
use FlexCrm\Analysis\NoGlobalNamespaceClassRule;
use FlexCrm\Analysis\NoHardcodedEntityTypeListRule;
use FlexCrm\Analysis\NoHardcodedRoleSlugRule;
use FlexCrm\Analysis\NoRawProblemExceptionRule;
use FlexCrm\Analysis\NoS17BusinessLiteralsInPackagesRule;
use FlexCrm\Analysis\RequireAppSeatOnVerticalEntrypointRule;
use PHPStan\Analyser\Error;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Positive & negative fixture verification for all 10 custom PHPStan rules (E2.5 §5 #4).
 *
 * @extends RuleTestCase<Rule>
 */
final class PhpStanCustomRulesTest extends RuleTestCase
{
    private ?Rule $activeRule = null;
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/flexcrm-phpstan-rules-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->tempDir, 0700, true));
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $item) {
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
            rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    protected function getRule(): Rule
    {
        if ($this->activeRule === null) {
            throw new \LogicException('Active rule must be initialized before calling gatherAnalyserErrors().');
        }

        return $this->activeRule;
    }

    private function writeFixture(string $relPath, string $phpCode): string
    {
        $full = $this->tempDir.'/'.ltrim($relPath, '/');
        $dir = dirname($full);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($full, $phpCode);

        return $full;
    }

    /**
     * @param list<Error> $errors
     * @return list<string>
     */
    private function identifiers(array $errors): array
    {
        return array_values(array_filter(array_map(
            static fn (Error $e): ?string => $e->getIdentifier(),
            $errors,
        ), 'is_string'));
    }

    public function test_rule_01_no_controller_in_infrastructure(): void
    {
        $this->activeRule = new NoControllerInInfrastructureRule();

        $clean = $this->writeFixture('modules/crm/Sales/src/Presentation/Http/DealController.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Presentation\Http;
            final class DealController {}
            PHP);
        self::assertSame([], $this->gatherAnalyserErrors([$clean]));

        $bad = $this->writeFixture('modules/crm/Sales/src/Infrastructure/Http/BadDealController.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Infrastructure\Http;
            final class BadDealController {}
            PHP);
        $errors = $this->gatherAnalyserErrors([$bad]);
        self::assertSame([NoControllerInInfrastructureRule::IDENTIFIER], $this->identifiers($errors));
        self::assertSame(4, $errors[0]->getLine());

        $badMcpStub = $this->writeFixture('modules/crm/Attendance/src/Infrastructure/Mcp/BadAttendanceMcpContributor.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Attendance\Infrastructure\Mcp;
            final class BadAttendanceMcpContributor {}
            PHP);
        self::assertSame(
            [NoControllerInInfrastructureRule::IDENTIFIER],
            $this->identifiers($this->gatherAnalyserErrors([$badMcpStub])),
        );

        $badRoutes = $this->writeFixture('modules/files/Collab/src/Infrastructure/Http/BadEditorProRoutes.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Collab\Infrastructure\Http;
            final class BadEditorProRoutes {}
            PHP);
        self::assertSame(
            [NoControllerInInfrastructureRule::IDENTIFIER],
            $this->identifiers($this->gatherAnalyserErrors([$badRoutes])),
        );

        $badRequest = $this->writeFixture('modules/crm/Workflows/src/Infrastructure/Http/WorkflowRequest.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Workflows\Infrastructure\Http;
            final class WorkflowRequest {}
            PHP);
        self::assertSame(
            [NoControllerInInfrastructureRule::IDENTIFIER],
            $this->identifiers($this->gatherAnalyserErrors([$badRequest])),
        );
    }

    public function test_rule_02_no_raw_problem_exception(): void
    {
        $this->activeRule = new NoRawProblemExceptionRule();

        $clean = $this->writeFixture('modules/crm/Sales/src/Domain/DealNotFoundProblem.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Domain;
            use FlexChassis\Kernel\Problem\DomainProblem;
            final class DealNotFoundProblem extends DomainProblem {}
            PHP);
        self::assertSame([], $this->gatherAnalyserErrors([$clean]));

        $bad = $this->writeFixture('modules/crm/Sales/src/Domain/RawDealProblem.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Domain;
            final class RawDealProblem extends \RuntimeException {}
            PHP);
        $errors = $this->gatherAnalyserErrors([$bad]);
        self::assertSame([NoRawProblemExceptionRule::IDENTIFIER], $this->identifiers($errors));
        self::assertSame(4, $errors[0]->getLine());
    }

    public function test_rule_03_no_hardcoded_role_slug(): void
    {
        $this->activeRule = new NoHardcodedRoleSlugRule();

        $clean = $this->writeFixture('modules/crm/Access/src/Infrastructure/RoleSeeder.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Access\Infrastructure;
            #[\Attribute]
            final class RoleBootstrapSeeder {}
            #[RoleBootstrapSeeder]
            final class RoleSeeder {
                public function seed(): string { return 'company_owner'; }
            }
            PHP);
        self::assertSame([], $this->gatherAnalyserErrors([$clean]));

        $bad = $this->writeFixture('modules/crm/Sales/src/Application/DealGuard.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Application;
            final class DealGuard {
                public function canEdit(string $role): bool {
                    return $role === 'company_owner';
                }
            }
            PHP);
        $errors = $this->gatherAnalyserErrors([$bad]);
        self::assertSame([NoHardcodedRoleSlugRule::IDENTIFIER], $this->identifiers($errors));
        self::assertSame(6, $errors[0]->getLine());
    }

    public function test_rule_04_no_hardcoded_entity_type_list(): void
    {
        $this->activeRule = new NoHardcodedEntityTypeListRule();

        $clean = $this->writeFixture('modules/crm/Sales/src/Infrastructure/SalesEntityTypeContributor.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Infrastructure;
            final class SalesEntityTypeContributor {
                /** @return list<string> */
                public function types(): array { return ['deal', 'lead', 'contact']; }
            }
            PHP);
        self::assertSame([], $this->gatherAnalyserErrors([$clean]));

        $bad = $this->writeFixture('modules/crm/Sales/src/Application/EntityRouter.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Application;
            final class EntityRouter {
                public function route(string $type): string {
                    return match ($type) {
                        'deal' => '/deals',
                        'lead' => '/leads',
                        default => '/',
                    };
                }
            }
            PHP);
        $errors = $this->gatherAnalyserErrors([$bad]);
        self::assertSame([NoHardcodedEntityTypeListRule::IDENTIFIER], $this->identifiers($errors));
        self::assertSame(6, $errors[0]->getLine());
    }

    public function test_rule_05_no_float_in_money_or_schema(): void
    {
        $this->activeRule = new NoFloatInMoneyOrSchemaRule();

        $clean = $this->writeFixture('modules/central/Billing/src/Domain/InvoicePriceDto.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Billing\Domain;
            final readonly class InvoicePriceDto {
                public function __construct(
                    public int $minorUnits,
                    public string $currency,
                    /** @x-non-monetary */
                    public float $displayRatio = 1.0,
                ) {}
            }
            PHP);
        self::assertSame([], $this->gatherAnalyserErrors([$clean]));

        $bad = $this->writeFixture('modules/central/Billing/src/Domain/BadTariffPriceDto.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Billing\Domain;
            final readonly class BadTariffPriceDto {
                public function __construct(
                    public float $amountRub,
                ) {}
            }
            PHP);
        $errors = $this->gatherAnalyserErrors([$bad]);
        self::assertSame([NoFloatInMoneyOrSchemaRule::IDENTIFIER], $this->identifiers($errors));
        self::assertSame(6, $errors[0]->getLine());
    }

    public function test_rule_06_no_direct_spl_autoload(): void
    {
        $this->activeRule = new NoDirectSplAutoloadRule();

        $clean = $this->writeFixture('modules/crm/Sales/src/Infrastructure/CleanBoot.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Infrastructure;
            final class CleanBoot {
                public function register(): void {}
            }
            PHP);
        self::assertSame([], $this->gatherAnalyserErrors([$clean]));

        $bad = $this->writeFixture('modules/crm/Sales/src/Infrastructure/BadBoot.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Infrastructure;
            final class BadBoot {
                public function register(): void {
                    spl_autoload_register(static function (string $c): void {});
                }
            }
            PHP);
        $errors = $this->gatherAnalyserErrors([$bad]);
        self::assertSame([NoDirectSplAutoloadRule::IDENTIFIER], $this->identifiers($errors));
        self::assertSame(6, $errors[0]->getLine());
    }

    public function test_rule_07_no_global_namespace_class(): void
    {
        $this->activeRule = new NoGlobalNamespaceClassRule();

        $clean = $this->writeFixture('apps/crm/database/migrations/2026_12_01_000001_anon.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            return new class {
                public function up(): void {}
            };
            PHP);
        self::assertSame([], $this->gatherAnalyserErrors([$clean]));

        $bad = $this->writeFixture('apps/files/bootstrap/GlobalHelper.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            final class GlobalLeakedHelper {}
            PHP);
        $errors = $this->gatherAnalyserErrors([$bad]);
        self::assertSame([NoGlobalNamespaceClassRule::IDENTIFIER], $this->identifiers($errors));
        self::assertSame(3, $errors[0]->getLine());
    }

    public function test_rule_08_no_s17_business_literals_in_packages(): void
    {
        $this->activeRule = new NoS17BusinessLiteralsInPackagesRule();

        $clean = $this->writeFixture('packages/runtime/src/CleanNeutralService.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexChassis\Runtime;
            final readonly class CleanNeutralService {
                public function __construct(public string $scopeColumn = 'scope_id') {}
            }
            PHP);
        self::assertSame([], $this->gatherAnalyserErrors([$clean]));

        $bad = $this->writeFixture('packages/runtime/src/LeakyChassisService.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexChassis\Runtime;
            final readonly class LeakyChassisService {
                public const string BAD_COLUMN = 'company_id';
            }
            PHP);
        $errors = $this->gatherAnalyserErrors([$bad]);
        self::assertSame([NoS17BusinessLiteralsInPackagesRule::IDENTIFIER], $this->identifiers($errors));
        self::assertSame(5, $errors[0]->getLine());
    }

    public function test_rule_09_require_app_seat_on_vertical_entrypoint(): void
    {
        $this->activeRule = new RequireAppSeatOnVerticalEntrypointRule();

        $clean = $this->writeFixture('modules/verticals/Construction/src/Application/Actions/CreateObjectAction.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Verticals\Construction\Application\Actions;
            use FlexCrm\Sdk\Attributes\RequiresEntitlement;
            #[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
            final readonly class CreateObjectAction {
                public function execute(): void {}
            }
            PHP);
        self::assertSame([], $this->gatherAnalyserErrors([$clean]));

        $bad = $this->writeFixture('modules/verticals/Construction/src/Application/Actions/UnprotectedSignKs2Action.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Verticals\Construction\Application\Actions;
            final readonly class UnprotectedSignKs2Action {
                public function execute(): void {}
            }
            PHP);
        $errors = $this->gatherAnalyserErrors([$bad]);
        self::assertSame([RequireAppSeatOnVerticalEntrypointRule::IDENTIFIER], $this->identifiers($errors));
        self::assertSame(4, $errors[0]->getLine());
    }

    public function test_rule_10_ban_mark_test_skipped_and_sqlite(): void
    {
        $this->activeRule = new BanMarkTestSkippedAndSqliteRule();

        $clean = $this->writeFixture('packages/kernel/tests/Unit/CleanPgFixtureTest.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexChassis\Kernel\Tests\Unit;
            use PHPUnit\Framework\TestCase;
            final class CleanPgFixtureTest extends TestCase {
                public function testPg(): void {
                    $driver = 'pgsql';
                    self::assertSame('pgsql', $driver);
                }
            }
            PHP);
        self::assertSame([], $this->gatherAnalyserErrors([$clean]));

        $dsn = 'sql'.'ite'.'::'.'mem'.'ory:';
        $bad = $this->writeFixture('packages/kernel/tests/Unit/BannedSkipAndSqliteTest.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexChassis\Kernel\Tests\Unit;
            use PHPUnit\Framework\TestCase;
            final class BannedSkipAndSqliteTest extends TestCase {
                public function testBad(): void {
                    $dsn = '
            PHP
            .$dsn
            .<<<'PHP'
            ';
                    self::markTestSkipped('no pg');
                }
            }
            PHP);
        $errors = $this->gatherAnalyserErrors([$bad]);
        $ids = $this->identifiers($errors);
        self::assertCount(2, $ids);
        self::assertSame([
            BanMarkTestSkippedAndSqliteRule::IDENTIFIER,
            BanMarkTestSkippedAndSqliteRule::IDENTIFIER,
        ], $ids);
    }
}
