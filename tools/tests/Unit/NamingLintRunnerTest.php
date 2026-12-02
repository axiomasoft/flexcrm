<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use FilesystemIterator;
use FlexCrm\Tools\Lint\NamingLintRunner;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class NamingLintRunnerTest extends TestCase
{
    private string $tempDir;
    private NamingLintRunner $runner;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/flexcrm-naming-lint-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->tempDir, 0700, true));
        $this->runner = new NamingLintRunner();
    }

    protected function tearDown(): void
    {
        if (! is_dir($this->tempDir)) {
            return;
        }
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

    private function writeFixture(string $relativePath, string $content): void
    {
        $fullPath = $this->tempDir.'/'.$relativePath;
        $dir = dirname($fullPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($fullPath, $content);
    }

    public function test_positive_canonical_names_pass_with_zero_errors(): void
    {
        $this->writeFixture('packages/kernel/composer.json', json_encode([
            'name' => 'axiomasoft/flex-kernel',
        ], JSON_THROW_ON_ERROR));

        $this->writeFixture('packages/kernel/src/Ports/AuditPort.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexChassis\Kernel\Ports;
            interface AuditPort {}
            PHP);

        $this->writeFixture('packages/sdk/composer.json', json_encode([
            'name' => 'axiomasoft/flex-sdk',
        ], JSON_THROW_ON_ERROR));

        $this->writeFixture('apps/crm/composer.json', json_encode([
            'name' => 'flexcrm/app-crm',
        ], JSON_THROW_ON_ERROR));

        $this->writeFixture('modules/crm/Sales/composer.json', json_encode([
            'name' => 'flexcrm/mod-sales',
        ], JSON_THROW_ON_ERROR));

        $this->writeFixture('modules/verticals/Construction/composer.json', json_encode([
            'name' => 'flexcrm/vertical-construction',
        ], JSON_THROW_ON_ERROR));

        $this->writeFixture('modules/crm/Sales/src/Domain/Contracts/DealRepository.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Domain\Contracts;
            interface DealRepository {}
            PHP);

        $this->writeFixture('modules/crm/Sales/src/Application/Actions/MoveDealStageAction.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Application\Actions;

            use FlexCrm\Sdk\Attributes\ExposeMcp;

            #[ExposeMcp(name: 'sales_move_deal_stage', description: 'Move deal stage')]
            final readonly class MoveDealStageAction
            {
                public const string HEADER = 'FlexCrm-Context';
                public const string GUC = 'flexcrm.account_id';
            }
            PHP);

        $this->writeFixture('modules/crm/Sales/src/Application/Queries/GetDealQuery.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Application\Queries;
            final readonly class GetDealQuery {}
            PHP);

        $this->writeFixture('contracts/crm/mcp-tools.json', json_encode([
            'tools' => [
                ['name' => 'sales_move_deal_stage'],
            ],
        ], JSON_THROW_ON_ERROR));

        $result = $this->runner->run($this->tempDir, strict: true);

        self::assertTrue($result['ok'], json_encode($result['violations'], JSON_PRETTY_PRINT));
        self::assertSame([], $result['violations']);
        self::assertGreaterThan(0, $result['scanned_files']);
    }

    public function test_negative_rejects_banned_suffixes_headers_gucs_mcp_names_composer_and_layout(): void
    {
        $this->writeFixture('modules/crm/Sales/src/Application/Handlers/CreateDealCommandHandler.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Application\Handlers;
            final class CreateDealCommandHandler {}
            PHP);

        $this->writeFixture('modules/crm/Sales/src/Domain/Contracts/DealRepositoryInterface.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Domain\Contracts;
            interface DealRepositoryInterface {}
            PHP);

        $this->writeFixture('modules/crm/Sales/src/Infrastructure/WireClient.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Infrastructure;

            use FlexCrm\Sdk\Attributes\ExposeMcp;

            #[ExposeMcp(name: 'sales.move_stage', description: 'Bad dotted MCP tool')]
            final class WireClient
            {
                public const string SIG_HEADER = 'X-FlexCrm-Signature';
                public const string LEGACY_GUC = "SELECT current_setting('app.tenant_id', true)";
            }
            PHP);

        $this->writeFixture('contracts/crm/mcp-tools.json', json_encode([
            'tools' => [
                ['name' => 'tsk_create'],
                ['name' => 'sales.move_stage'],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->writeFixture('modules/crm/Sales/composer.json', json_encode([
            'name' => 'flexcrm/sales-bad',
        ], JSON_THROW_ON_ERROR));

        $this->writeFixture('modules/legacyflat/src/Foo.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\LegacyFlat;
            final class Foo {}
            PHP);

        $result = $this->runner->run($this->tempDir, strict: true);

        self::assertFalse($result['ok']);
        $byRule = [];
        foreach ($result['violations'] as $violation) {
            $byRule[$violation['rule']][] = $violation;
        }

        self::assertArrayHasKey(NamingLintRunner::RULE_SCENARIO_SUFFIX, $byRule);
        self::assertSame('CreateDealCommandHandler', $byRule[NamingLintRunner::RULE_SCENARIO_SUFFIX][0]['symbol']);

        self::assertArrayHasKey(NamingLintRunner::RULE_INTERFACE_SUFFIX, $byRule);
        self::assertSame('DealRepositoryInterface', $byRule[NamingLintRunner::RULE_INTERFACE_SUFFIX][0]['symbol']);

        self::assertArrayHasKey(NamingLintRunner::RULE_WIRE_HEADER, $byRule);
        self::assertSame('X-FlexCrm-Signature', $byRule[NamingLintRunner::RULE_WIRE_HEADER][0]['symbol']);

        self::assertArrayHasKey(NamingLintRunner::RULE_PG_GUC, $byRule);
        self::assertSame('app.tenant_id', $byRule[NamingLintRunner::RULE_PG_GUC][0]['symbol']);

        self::assertArrayHasKey(NamingLintRunner::RULE_MCP_NAME, $byRule);
        $mcpSymbols = array_column($byRule[NamingLintRunner::RULE_MCP_NAME], 'symbol');
        self::assertContains('sales.move_stage', $mcpSymbols);
        self::assertContains('tsk_create', $mcpSymbols);

        self::assertArrayHasKey(NamingLintRunner::RULE_COMPOSER_NAME, $byRule);
        self::assertArrayHasKey(NamingLintRunner::RULE_MODULE_LAYOUT, $byRule);
    }

    public function test_ratchet_mode_blocks_new_violations_while_tracking_registered_phase_debt(): void
    {
        $this->writeFixture('modules/messenger/src/Dummy.php', "<?php\nnamespace FlexCrm\\Modules\\Messenger;\nfinal class Dummy {}\n");
        $this->writeFixture('packages/sdk/src/BadServiceInterface.php', "<?php\nnamespace FlexCrm\\Sdk;\ninterface BadServiceInterface {}\n");
        $this->writeFixture('modules/crm/Sales/src/Application/NewBadCommandHandler.php', "<?php\nnamespace FlexCrm\\Modules\\Sales\\Application;\nfinal class NewBadCommandHandler {}\n");

        $ratchet = $this->runner->run($this->tempDir, strict: false);

        self::assertFalse($ratchet['ok']);
        // Flat modules/messenger layout is ratcheted to E3.1
        self::assertNotEmpty($ratchet['ratcheted']);
        self::assertSame('E3.1', $ratchet['ratcheted'][0]['target_card']);
        // Both new violations (in packages/sdk AND a new file in modules/) MUST fail immediately even in ratchet mode
        self::assertCount(2, $ratchet['violations']);
        $paths = array_column($ratchet['violations'], 'path');
        self::assertContains('packages/sdk/src/BadServiceInterface.php', $paths);
        self::assertContains('modules/crm/Sales/src/Application/NewBadCommandHandler.php', $paths);
    }

    public function test_rejects_banned_app_guc_literals_in_neutral_chassis_packages(): void
    {
        $this->writeFixture('packages/kernel/src/TenantHelper.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexChassis\Kernel;
            final class TenantHelper {
                public const string BANNED = 'app.tenant_id';
            }
            PHP);

        $ratchet = $this->runner->run($this->tempDir, strict: false);
        self::assertFalse($ratchet['ok']);
        self::assertCount(1, $ratchet['violations']);
        self::assertSame(NamingLintRunner::RULE_PG_GUC, $ratchet['violations'][0]['rule']);
        self::assertSame('app.tenant_id', $ratchet['violations'][0]['symbol']);

        $strict = $this->runner->run($this->tempDir, strict: true);
        self::assertFalse($strict['ok']);
        self::assertCount(1, $strict['violations']);
        self::assertSame(NamingLintRunner::RULE_PG_GUC, $strict['violations'][0]['rule']);
    }
}
