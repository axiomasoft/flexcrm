<?php

declare(strict_types=1);

namespace FlexCrm\Gate\Tests;

use Flex\Outbox\Database\Migrations\IntegrationSchemaInstaller;
use Flex\Wire\Signing\WireHeaderConfig;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../bin/workspace';
require_once __DIR__.'/../../testing/autoload-platform.php';

use function FlexCrm\Gate\json;
use function FlexCrm\Gate\run;
use function FlexCrm\Gate\writeJson;

use const FlexCrm\Gate\ROOT;

final class CellsManifestSyncTest extends TestCase
{
    private string $temp;

    protected function setUp(): void
    {
        $this->temp = sys_get_temp_dir().'/flexcrm-cells-sync-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->temp, 0700));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->temp)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->temp, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->temp);
    }

    public function testSyncCellsCheckPassesAndMatchesCellsSchemaAndOwnership(): void
    {
        [$code, $out, $err] = $this->runPhp([ROOT.'/tools/bin/sync-cells', '--check']);
        self::assertSame(0, $code, "sync-cells failed: {$err}");
        self::assertStringContainsString('sync-cells --check OK (6 cells verified)', $out);

        $cellsManifest = json(ROOT.'/architecture/manifests/cells.json');
        $cellsSchema = json(ROOT.'/architecture/schemas/cells.schema.json');
        $ownership = json(ROOT.'/architecture/manifests/data-ownership.json');

        self::assertSame(1, $cellsManifest['schema_version']);
        self::assertSame('central', $cellsManifest['control_plane_cell']);
        self::assertCount(6, $cellsManifest['cells']);
        self::assertSame($cellsSchema['properties']['role_suffixes']['const'], $cellsManifest['role_suffixes']);

        $totalRoles = count($cellsManifest['cells']) * count($cellsManifest['role_suffixes']) + count($cellsManifest['utility_roles']);
        self::assertSame(33, $totalRoles);
        self::assertSame(33, $ownership['cluster_roles']['total_fixed_roles']);

        $cellAssertionsSource = (string) file_get_contents(ROOT.'/tools/tests/Gate/CellAssertions.php');
        self::assertStringNotContainsString("service['id'] === 'feed'", $cellAssertionsSource);
        self::assertStringNotContainsString("service['id'] !== 'feed'", $cellAssertionsSource);
    }

    public function testSyncCellsFailsClosedOnLegacyAppsCommsOrResourceCollisions(): void
    {
        $fixture = $this->createMinimalSyncFixture();
        [$code] = $this->runPhp([ROOT.'/tools/bin/sync-cells', '--check', '--root='.$fixture]);
        self::assertSame(0, $code);

        // 1. Legacy apps/comms directory must fail.
        mkdir($fixture.'/apps/comms', 0700, true);
        [$failCode, , $failErr] = $this->runPhp([ROOT.'/tools/bin/sync-cells', '--check', '--root='.$fixture]);
        self::assertNotSame(0, $failCode);
        self::assertStringContainsString('apps/comms', $failErr);
        rmdir($fixture.'/apps/comms');

        // 2. Colliding redis_prefix must fail G-CELL-02.
        $cellsPath = $fixture.'/architecture/manifests/cells.json';
        $origCells = json($cellsPath);
        $badRedis = $origCells;
        $badRedis['cells'][4]['redis_prefix'] = 'messenger_';
        writeJson($cellsPath, $badRedis);
        [$failCode, , $failErr] = $this->runPhp([ROOT.'/tools/bin/sync-cells', '--check', '--root='.$fixture]);
        self::assertNotSame(0, $failCode);
        self::assertStringContainsString('redis_prefix', $failErr);

        // A unique prefix still has to match the one derived by the platform.
        $badRedis['cells'][4]['redis_prefix'] = 'other_cell_';
        writeJson($cellsPath, $badRedis);
        [$failCode, , $failErr] = $this->runPhp([ROOT.'/tools/bin/sync-cells', '--check', '--root='.$fixture]);
        self::assertNotSame(0, $failCode);
        self::assertStringContainsString("implies redis_prefix 'feed_'", $failErr);

        // 3. Colliding owned_schemas in same plane must fail G-CELL-02.
        $badSchema = $origCells;
        $badSchema['cells'][4]['owned_schemas'][] = 'messenger';
        writeJson($cellsPath, $badSchema);
        [$failCode, , $failErr] = $this->runPhp([ROOT.'/tools/bin/sync-cells', '--check', '--root='.$fixture]);
        self::assertNotSame(0, $failCode);
        self::assertStringContainsString('owned_schemas:tenant', $failErr);
    }

    public function testWireHeaderConfigAndOutboxInstallerRejectEmptyS17Inputs(): void
    {
        try {
            new WireHeaderConfig('FlexCrm', 'messenger', [], 'central');
            self::fail('Expected WireHeaderConfig to reject empty cells.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $installerPath = ROOT.'/apps/central/vendor/flexcms/outbox/database/migrations/integration_schema_installer.php';
        if (! is_file($installerPath) && is_string(getenv('FLEXCMS_DIR')) && getenv('FLEXCMS_DIR') !== '') {
            $installerPath = rtrim((string) getenv('FLEXCMS_DIR'), '/').'/core/outbox/database/migrations/integration_schema_installer.php';
        }
        require_once $installerPath;
        $installer = new IntegrationSchemaInstaller();
        $this->expectException(InvalidArgumentException::class);
        $installer->installSql(roleToCellMap: []);
    }

    public function testSyncCellsRejectsAnUnregisteredInstalledModule(): void
    {
        $fixture = $this->createMinimalSyncFixture();
        $path = $fixture.'/architecture/manifests/modules.json';
        $manifest = json($path);
        $manifest['modules'] = array_values(array_filter($manifest['modules'],
            static fn (array $module): bool => $module['id'] !== 'Boards'));
        writeJson($path, $manifest);

        [$code, , $error] = $this->runPhp([ROOT.'/tools/bin/sync-cells', '--check', '--root='.$fixture]);
        self::assertNotSame(0, $code);
        self::assertStringContainsString("Local Composer package 'modules/crm/Boards' is missing", $error);
        self::assertStringContainsString('apps/crm/composer.json module requirements', $error);
        self::assertStringContainsString('apps/crm/service.json modules', $error);
    }

    public function testFeedAndMessengerDatabasesAndSecretsAreStrictlyIsolated(): void
    {
        $feedDb = (string) file_get_contents(ROOT.'/apps/feed/config/database.php');
        self::assertStringNotContainsString('reverb_state', $feedDb);
        self::assertStringNotContainsString("'comms_'", $feedDb);
        self::assertStringContainsString('feed,audit,integration,ext,pg_temp', $feedDb);

        $msgDb = (string) file_get_contents(ROOT.'/apps/messenger/config/database.php');
        self::assertStringContainsString('messenger_reverb_', $msgDb);
        self::assertStringContainsString('messenger,notifications,integration,ext,pg_temp', $msgDb);
        self::assertStringNotContainsString("'comms_'", $msgDb);

        self::assertDirectoryDoesNotExist(ROOT.'/contracts/comms');
        foreach (['openapi.yaml', 'asyncapi.yaml', 'wire.json', 'mcp-tools.json'] as $file) {
            self::assertFileExists(ROOT.'/contracts/messenger/'.$file);
            self::assertFileExists(ROOT.'/contracts/feed/'.$file);
        }
    }

    public function testSyncCellsRejectsInvalidProfilesSubset(): void
    {
        $fixture = $this->createMinimalSyncFixture();
        $profilesPath = $fixture.'/architecture/manifests/profiles.json';
        $orig = json($profilesPath);

        $withCentral = $orig;
        $withCentral['profiles']['modular-box']['cells'][] = 'central';
        writeJson($profilesPath, $withCentral);
        [$code, , $err] = $this->runPhp([ROOT.'/tools/bin/sync-cells', '--check', '--root='.$fixture]);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('central', $err);

        $withExt = $orig;
        $withExt['profiles']['modular-box']['database']['schemas_by_cell']['crm'][] = 'ext';
        writeJson($profilesPath, $withExt);
        [$code, , $err] = $this->runPhp([ROOT.'/tools/bin/sync-cells', '--check', '--root='.$fixture]);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('schemas_by_cell.crm', $err);
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function runPhp(array $args): array
    {
        $errFile = $this->temp.'/stderr.log';
        $proc = proc_open(
            array_merge([PHP_BINARY], $args),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
            $pipes,
            ROOT,
        );
        self::assertIsResource($proc);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($proc), $stdout, (string) file_get_contents($errFile)];
    }

    private function createMinimalSyncFixture(): string
    {
        $dst = $this->temp.'/repo';
        $dirs = [
            'architecture/manifests',
            'architecture/schemas',
            'architecture/generated/ast-facts',
            'contracts/_shared',
            'docker',
            'tools/deptrac',
            'modules/central',
            'modules/crm',
            'modules/verticals',
            'modules/files',
            'modules/messenger',
            'modules/feed',
            'modules/ai',
        ];
        foreach ($dirs as $d) {
            mkdir($dst.'/'.$d, 0700, true);
        }
        foreach (['central', 'crm', 'files', 'messenger', 'feed', 'ai'] as $c) {
            mkdir($dst."/apps/{$c}/config", 0700, true);
            mkdir($dst."/contracts/{$c}", 0700, true);
            copy(ROOT."/apps/{$c}/service.json", $dst."/apps/{$c}/service.json");
            copy(ROOT."/apps/{$c}/composer.json", $dst."/apps/{$c}/composer.json");
            if (is_file(ROOT."/apps/{$c}/config/runtime.php")) {
                copy(ROOT."/apps/{$c}/config/runtime.php", $dst."/apps/{$c}/config/runtime.php");
            }
            copy(ROOT."/tools/deptrac/modules-{$c}.yaml", $dst."/tools/deptrac/modules-{$c}.yaml");
        }
        foreach (glob(ROOT.'/modules/*/*/composer.json') as $file) {
            $target = $dst.substr($file, strlen(ROOT));
            mkdir(dirname($target), 0700, true);
            copy($file, $target);
        }
        foreach ([
            'architecture/manifests/cells.json',
            'architecture/manifests/data-ownership.json',
            'architecture/manifests/modules.json',
            'architecture/manifests/capabilities.json',
            'architecture/manifests/profiles.json',
            'architecture/manifests/version-exceptions.json',
            'architecture/schemas/cells.schema.json',
            'architecture/schemas/data-ownership.schema.json',
            'architecture/schemas/modules.schema.json',
            'architecture/schemas/profiles.schema.json',
            'architecture/schemas/service.schema.json',
            'contracts/_shared/wire-envelope.schema.json',
            'contracts/_shared/outbox-event.schema.json',
            'contracts/_shared/mcp-tool-descriptor.schema.json',
            'docker/app.Dockerfile',
            'compose.prod.yaml',
        ] as $file) {
            copy(ROOT.'/'.$file, $dst.'/'.$file);
        }
        mkdir($dst.'/apps/box', 0700, true);
        copy(ROOT.'/apps/box/composer.json', $dst.'/apps/box/composer.json');
        foreach (['box-crm', 'box-crm-cms', 'box-crm-cms-store'] as $edition) {
            mkdir($dst.'/editions/'.$edition, 0700, true);
            copy(ROOT.'/editions/'.$edition.'/edition.json', $dst.'/editions/'.$edition.'/edition.json');
        }
        mkdir($dst.'/docker/box', 0700, true);
        copy(ROOT.'/docker/box/compose.yaml', $dst.'/docker/box/compose.yaml');
        foreach (['central', 'crm', 'files', 'messenger', 'feed', 'ai'] as $cell) {
            $rel = "docker/cells/{$cell}/compose.yaml";
            if (!is_file(ROOT.'/'.$rel)) {
                continue;
            }
            mkdir($dst.'/'.dirname($rel), 0700, true);
            copy(ROOT.'/'.$rel, $dst.'/'.$rel);
        }

        return $dst;
    }
}
