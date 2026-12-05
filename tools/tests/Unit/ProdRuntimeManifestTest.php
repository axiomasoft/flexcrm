<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use FlexChassis\Runtime\Database\DatabaseConfigFactory;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\SchedulingMutex;
use Illuminate\Container\Container;
use Pdo\Pgsql;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class ProdRuntimeManifestTest extends TestCase
{
    private string $repoRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
    }

    public function testArtifactsLockContainsValidSha256AndHttpsUrlsForAllTargets(): void
    {
        $lockPath = $this->repoRoot.'/docker/artifacts.lock';
        self::assertFileExists($lockPath);

        $raw = (string) file_get_contents($lockPath);
        self::assertStringNotContainsString('TODO', $raw);
        self::assertStringNotContainsString('PLACEHOLDER', $raw);

        /** @var array<string, mixed> $lock */
        $lock = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $artifacts = $lock['artifacts'] ?? null;
        self::assertIsArray($artifacts);
        self::assertGreaterThanOrEqual(4, count($artifacts));

        foreach (['composer', 'libreoffice', 'node', 'pgbouncer', 'typst'] as $required) {
            self::assertArrayHasKey($required, $artifacts);
            foreach (['linux/amd64', 'linux/arm64'] as $arch) {
                self::assertArrayHasKey($arch, $artifacts[$required]);
                $entry = $artifacts[$required][$arch];
                self::assertIsArray($entry);
                self::assertStringStartsWith('https://', (string) ($entry['url'] ?? ''));
                self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) ($entry['sha256'] ?? ''));
                self::assertNotSame('', (string) ($entry['version'] ?? ''));
            }
        }

        $images = $lock['images'] ?? null;
        self::assertIsArray($images);
        foreach (['php_fpm_base', 'pgbouncer', 'node_build', 'edge_proxy'] as $img) {
            self::assertArrayHasKey($img, $images);
            self::assertMatchesRegularExpression('/\Asha256:[0-9a-f]{64}\z/', (string) ($images[$img]['index_digest'] ?? ''));
            self::assertMatchesRegularExpression('/\Asha256:[0-9a-f]{64}\z/', (string) ($images[$img]['platform_digests']['linux/amd64'] ?? ''));
            self::assertMatchesRegularExpression('/\Asha256:[0-9a-f]{64}\z/', (string) ($images[$img]['platform_digests']['linux/arm64'] ?? ''));
        }

        $verifyCmd = $this->runCmd([PHP_BINARY, $this->repoRoot.'/tools/bin/image', '--verify-lock', $lockPath]);
        self::assertSame(0, $verifyCmd['code'], $verifyCmd['stderr'].$verifyCmd['stdout']);
    }

    public function testDockerfileDefinesSevenCanonicalStagesAndHardenedPhpIni(): void
    {
        $dockerfilePath = $this->repoRoot.'/docker/app.Dockerfile';
        self::assertFileExists($dockerfilePath);
        $dockerfile = (string) file_get_contents($dockerfilePath);

        preg_match_all('/^FROM\s+.*\s+AS\s+([a-z0-9-]+)\s*$/m', $dockerfile, $matches);
        self::assertSame(
            ['base-php', 'artifact-fetcher', 'frontend-builder', 'composer-prod', 'cell-slim', 'cell-files-heavy', 'dev-tools'],
            $matches[1] ?? [],
        );

        foreach ([
            'FROM php@sha256:',
            'fetch-verified-artifact.sh',
            '--mount=type=secret',
            '--classmap-authoritative',
            '! command -v node',
            '! command -v composer',
            '! command -v libreoffice',
            '! command -v soffice',
            '! command -v typst',
            'ln -sf /usr/local/bin/flexcrm-soffice /usr/local/bin/soffice',
            'MacroSecurityLevel',
            'BlockUntrustedRefererLinks',
            'PR_SET_SECCOMP',
            '/tmp/lo-job-XXXXXX',
            'STOPSIGNAL SIGQUIT',
            'STOPSIGNAL SIGTERM',
        ] as $needle) {
            self::assertStringContainsString($needle, $dockerfile);
        }
        self::assertStringNotContainsString('envsubst', $dockerfile);

        $runtimeIni = (string) file_get_contents($this->repoRoot.'/docker/php/runtime.ini');
        foreach ([
            'serialize_precision=-1',
            'session.upload_progress.enabled=0',
            'zend.exception_ignore_args=On',
            'expose_php=Off',
            'zend.assertions=-1',
            'pgsql.allow_persistent=Off',
        ] as $ini) {
            self::assertStringContainsString($ini, $runtimeIni);
        }

        $fpmPool = (string) file_get_contents($this->repoRoot.'/docker/php/fpm-pool.conf.tmpl');
        self::assertStringContainsString('user = 10001', $fpmPool);
        self::assertStringContainsString('group = 10001', $fpmPool);
        self::assertStringContainsString('pm.max_requests = ${FPM_EFFECTIVE_MAX_REQUESTS:-1}', $fpmPool);
        self::assertStringContainsString('process_control_timeout = 25s', $fpmPool);
        self::assertStringContainsString('php_admin_value[serialize_precision] = -1', $fpmPool);
        self::assertStringContainsString('php_admin_value[session.upload_progress.enabled] = 0', $fpmPool);
        self::assertStringContainsString('php_admin_flag[zend.exception_ignore_args] = on', $fpmPool);

        $renderedPool = preg_replace_callback(
            '/\$\{([A-Za-z_][A-Za-z0-9_]*)(?::-([^}]*))?\}/',
            static fn (array $m): string => $m[2] ?? '',
            $fpmPool,
        );
        self::assertIsString($renderedPool);
        self::assertDoesNotMatchRegularExpression('/\$\{[A-Za-z_]/', $renderedPool);
        if (is_executable('/usr/local/sbin/php-fpm')) {
            $tmpFpmConf = sys_get_temp_dir().'/flexcrm-fpm-pool-test-'.bin2hex(random_bytes(4)).'.conf';
            file_put_contents($tmpFpmConf, $renderedPool);
            try {
                $fpmCheck = $this->runCmd(['/usr/local/sbin/php-fpm', '-y', $tmpFpmConf, '-tt']);
                self::assertSame(0, $fpmCheck['code'], $fpmCheck['stderr'].$fpmCheck['stdout']);
            } finally {
                @unlink($tmpFpmConf);
            }
        }
    }

    public function testImageMetricsCalculatesCompressedAndUncompressedOciLayerBytes(): void
    {
        $tmpDir = sys_get_temp_dir().'/flexcrm-oci-metrics-'.bin2hex(random_bytes(6));
        mkdir($tmpDir.'/blobs/sha256', 0775, true);
        $tarPath = $tmpDir.'/image.tar';

        try {
            $layer1Raw = str_repeat("flexcrm-oci-layer-1-payload\n", 512);
            $layer2Raw = str_repeat("flexcrm-oci-layer-2-payload\n", 256);
            $layer1Gz = gzencode($layer1Raw, 9);
            $layer2Gz = gzencode($layer2Raw, 9);
            self::assertIsString($layer1Gz);
            self::assertIsString($layer2Gz);
            self::assertLessThan(strlen($layer1Raw), strlen($layer1Gz));

            $l1Hex = hash('sha256', $layer1Gz);
            $l2Hex = hash('sha256', $layer2Gz);
            $manifestJson = json_encode([
                'schemaVersion' => 2,
                'mediaType' => 'application/vnd.oci.image.manifest.v1+json',
                'layers' => [
                    ['mediaType' => 'application/vnd.oci.image.layer.v1.tar+gzip', 'digest' => 'sha256:'.$l1Hex, 'size' => strlen($layer1Gz)],
                    ['mediaType' => 'application/vnd.oci.image.layer.v1.tar+gzip', 'digest' => 'sha256:'.$l2Hex, 'size' => strlen($layer2Gz)],
                ],
            ], JSON_THROW_ON_ERROR);
            $manifestHex = hash('sha256', $manifestJson);

            $attestJson = json_encode(['schemaVersion' => 2, 'layers' => []], JSON_THROW_ON_ERROR);
            $attestHex = hash('sha256', $attestJson);

            $indexBlobJson = json_encode([
                'schemaVersion' => 2,
                'mediaType' => 'application/vnd.oci.image.index.v1+json',
                'manifests' => [
                    [
                        'mediaType' => 'application/vnd.oci.image.manifest.v1+json',
                        'digest' => 'sha256:'.$manifestHex,
                        'size' => strlen($manifestJson),
                        'platform' => ['os' => 'linux', 'architecture' => 'amd64'],
                    ],
                    [
                        'mediaType' => 'application/vnd.oci.image.manifest.v1+json',
                        'digest' => 'sha256:'.$attestHex,
                        'size' => strlen($attestJson),
                        'platform' => ['os' => 'unknown', 'architecture' => 'unknown'],
                        'annotations' => ['vnd.docker.reference.type' => 'attestation-manifest'],
                    ],
                ],
            ], JSON_THROW_ON_ERROR);
            $indexBlobHex = hash('sha256', $indexBlobJson);

            $topIndexJson = json_encode([
                'schemaVersion' => 2,
                'manifests' => [
                    [
                        'mediaType' => 'application/vnd.oci.image.index.v1+json',
                        'digest' => 'sha256:'.$indexBlobHex,
                        'size' => strlen($indexBlobJson),
                    ],
                ],
            ], JSON_THROW_ON_ERROR);

            $this->writeUstarArchive($tarPath, [
                'index.json' => $topIndexJson,
                'oci-layout' => '{"imageLayoutVersion":"1.0.0"}',
                'blobs/sha256/'.$indexBlobHex => $indexBlobJson,
                'blobs/sha256/'.$manifestHex => $manifestJson,
                'blobs/sha256/'.$attestHex => $attestJson,
                'blobs/sha256/'.$l1Hex => $layer1Gz,
                'blobs/sha256/'.$l2Hex => $layer2Gz,
            ]);

            $res = $this->runCmd([
                PHP_BINARY,
                $this->repoRoot.'/tools/bin/image',
                'metrics',
                '--oci='.$tarPath,
                '--platform=linux/amd64',
                '--json',
            ]);
            self::assertSame(0, $res['code'], $res['stderr'].$res['stdout']);
            /** @var array{compressed_bytes: int, uncompressed_bytes: int, layer_count: int} $metrics */
            $metrics = json_decode($res['stdout'], true, 512, JSON_THROW_ON_ERROR);

            $expectedCompressed = strlen($layer1Gz) + strlen($layer2Gz);
            $expectedUncompressed = strlen($layer1Raw) + strlen($layer2Raw);
            self::assertSame(2, $metrics['layer_count']);
            self::assertSame($expectedCompressed, $metrics['compressed_bytes']);
            self::assertSame($expectedUncompressed, $metrics['uncompressed_bytes']);
            self::assertGreaterThan($metrics['compressed_bytes'], $metrics['uncompressed_bytes']);
            self::assertNotSame(filesize($tarPath), $metrics['compressed_bytes']);
        } finally {
            foreach (glob($tmpDir.'/blobs/sha256/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir.'/blobs/sha256');
            @rmdir($tmpDir.'/blobs');
            @unlink($tarPath);
            @rmdir($tmpDir);
        }
    }

    public function testComposeProdEnforcesFourNetZeroTrustSixSchedulersPgBouncerAndReverb(): void
    {
        $composePath = $this->repoRoot.'/compose.prod.yaml';
        self::assertFileExists($composePath);

        /** @var array<string, mixed> $compose */
        $compose = $this->parseComposeProject($composePath);
        $networks = $compose['networks'] ?? [];
        self::assertIsArray($networks);
        self::assertArrayNotHasKey('flexcrm-internal', $networks);
        $netKeys = array_keys($networks);
        sort($netKeys);
        self::assertSame(['net-data', 'net-edge', 'net-egress', 'net-mesh'], $netKeys);
        self::assertFalse($networks['net-edge']['internal']);
        self::assertTrue($networks['net-mesh']['internal']);
        self::assertTrue($networks['net-data']['internal']);
        self::assertFalse($networks['net-egress']['internal']);

        $services = $compose['services'] ?? [];
        self::assertIsArray($services);
        $rawCompose = $this->composeProjectText($composePath);
        self::assertStringNotContainsString('dev-tools', $rawCompose);
        self::assertStringNotContainsString('centrifugo', strtolower($rawCompose));

        $cells = [
            'central' => 'cp_worker',
            'crm' => 'crm_core_worker',
            'files' => 'office_files_worker',
            'messenger' => 'messenger_worker',
            'feed' => 'feed_worker',
            'ai' => 'ai_gateway_worker',
        ];
        foreach ($cells as $cell => $workerRole) {
            $schedName = $cell.'-scheduler';
            self::assertArrayHasKey($schedName, $services);
            $sched = $services[$schedName];
            self::assertSame('10001:10001', $sched['user']);
            self::assertTrue($sched['init']);
            self::assertTrue($sched['read_only']);
            self::assertContains('ALL', $sched['cap_drop']);
            self::assertContains('no-new-privileges:true', $sched['security_opt']);
            self::assertSame(256, $sched['pids_limit']);
            self::assertSame(['net-mesh', 'net-data'], $sched['networks']);
            self::assertSame(['schedule:work'], $sched['command']);
            self::assertSame($workerRole, $sched['environment']['DB_USERNAME']);
            self::assertSame('pgbouncer', $sched['environment']['DB_HOST']);
            self::assertSame('6432', $sched['environment']['DB_PORT']);
            self::assertContains('runtime:progress-check', $sched['healthcheck']['test']);
        }

        foreach (['files-worker-heavy', 'pgbouncer', 'reverb', 'edge-proxy', 'proxyma', 'clamav', 'clamav-freshclam'] as $svc) {
            self::assertArrayHasKey($svc, $services);
        }

        foreach ($services as $svcName => $svcDef) {
            if ($svcName === 'edge-proxy') {
                self::assertNotEmpty($svcDef['ports'] ?? []);
                continue;
            }
            self::assertArrayNotHasKey('ports', $svcDef, "Service {$svcName} must not publish host ports.");
        }
        self::assertStringContainsString('488422e38cff912895d0d65d8963fcd306e6ac589a724398b6eb8e294e94d624', (string) ($services['pgbouncer']['image'] ?? ''));
    }

    public function testSchedulesManifestCoversAllSixCellsWithoutOrphansOrMissingCommands(): void
    {
        $schedulesPath = $this->repoRoot.'/architecture/manifests/schedules.json';
        self::assertFileExists($schedulesPath);

        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents($schedulesPath), true, 512, JSON_THROW_ON_ERROR);
        $cells = $manifest['cells'] ?? null;
        self::assertIsArray($cells);
        $cellNames = array_keys($cells);
        sort($cellNames);
        self::assertSame(['ai', 'central', 'crm', 'feed', 'files', 'messenger'], $cellNames);

        $knownCommands = $this->discoverArtisanCommands();
        self::assertNotEmpty($knownCommands);

        $vendorAutoload = is_file('/sova_vendor/autoload.php')
            ? '/sova_vendor/autoload.php'
            : $this->repoRoot.'/tools/vendor/autoload.php';
        $shims = is_file('/sup/laravel13_shims.php') ? '/sup/laravel13_shims.php' : null;

        foreach ($cellNames as $cell) {
            $cellCfg = $cells[$cell];
            self::assertTrue($cellCfg['always_on_one_server']);
            self::assertSame('central', $cellCfg['lock_store']);
            $tasks = $cellCfg['tasks'] ?? [];
            self::assertNotEmpty($tasks);

            $kernelPath = $this->repoRoot."/apps/{$cell}/app/Console/Kernel.php";
            self::assertFileExists($kernelPath);

            $cellAutoload = $this->repoRoot."/apps/{$cell}/vendor/autoload.php";
            $probe = $this->buildKernelProbeScript($vendorAutoload, $shims, $kernelPath, is_file($cellAutoload) ? $cellAutoload : null);
            $res = $this->runCmd([PHP_BINARY, '-r', $probe]);
            self::assertSame(0, $res['code'], "Kernel probe failed for {$cell}: stdout={$res['stdout']} stderr={$res['stderr']}");

            /** @var array{always: bool, events: list<array{name: ?string, cron: string, on_one_server: bool, without_overlapping: bool, ttl: int}>} $actual */
            $actual = json_decode($res['stdout'], true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($actual['always'], "{$cell} must enable Schedule::alwaysOnOneServer()");

            $expectedNames = [];
            foreach ($tasks as $task) {
                $name = (string) $task['name'];
                self::assertFalse(str_starts_with($name, 'comms:'));
                self::assertFalse(str_starts_with($name, 'social:'));
                if ($task['kind'] === 'command') {
                    self::assertArrayHasKey((string) $task['target'], $knownCommands, "Unknown scheduled command {$task['target']} in {$cell}");
                }
                $expectedNames[$name] = $task;
            }

            $actualNames = [];
            foreach ($actual['events'] as $event) {
                $evName = (string) ($event['name'] ?? '');
                self::assertNotSame('', $evName);
                self::assertTrue($event['on_one_server'], "{$cell}:{$evName} must enable onOneServer");
                self::assertTrue($event['without_overlapping'], "{$cell}:{$evName} must enable withoutOverlapping");
                $actualNames[$evName] = $event;
            }

            self::assertSame(array_keys($expectedNames), array_keys($actualNames), "Schedule mismatch for cell {$cell}");
        }
    }

    public function testReverbConfigSeparatesEndpointsRejectsWildcardsAndBansListenNotify(): void
    {
        $reverbPath = $this->repoRoot.'/apps/messenger/config/reverb.php';
        $raw = (string) file_get_contents($reverbPath);
        self::assertDoesNotMatchRegularExpression('/\bLISTEN\b|\bNOTIFY\b/i', $raw);

        $probeCode = sprintf(
            'function env($k, $d = null) { $v = getenv($k); return $v === false ? $d : $v; } '
            .'$cfg = require %s; echo json_encode(["endpoints" => $cfg["endpoints"], "scaling" => $cfg["servers"]["reverb"]["scaling"]["enabled"], "origins" => $cfg["apps"]["apps"][0]["allowed_origins"]], JSON_THROW_ON_ERROR);',
            var_export($reverbPath, true),
        );
        $ok = $this->runCmd([PHP_BINARY, '-r', $probeCode], [
            'REVERB_ALLOWED_ORIGINS' => 'app.flex1.ru,https://ws.flex1.ru',
            'REVERB_INTERNAL_PUBLISH_URL' => 'http://reverb:8081',
            'REVERB_PUBLIC_HOST' => 'app.flex1.ru',
            'REVERB_PUBLIC_SCHEME' => 'https',
            'REVERB_APP_KEY' => 'test-key',
            'REVERB_APP_SECRET' => 'test-secret',
        ]);
        self::assertSame(0, $ok['code'], $ok['stderr']);
        $parsed = json_decode($ok['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(8081, $parsed['endpoints']['listen_port']);
        self::assertSame('http://reverb:8081', $parsed['endpoints']['internal_publish_url']);
        self::assertSame('https', $parsed['endpoints']['public_scheme']);
        self::assertTrue($parsed['endpoints']['pg_pubsub_forbidden']);
        self::assertTrue($parsed['scaling']);
        self::assertSame(['app.flex1.ru', 'ws.flex1.ru'], $parsed['origins']);

        $bad = $this->runCmd([PHP_BINARY, '-r', $probeCode], [
            'REVERB_ALLOWED_ORIGINS' => '*',
            'REVERB_APP_KEY' => 'test-key',
            'REVERB_APP_SECRET' => 'test-secret',
        ]);
        self::assertNotSame(0, $bad['code'], 'Wildcard REVERB_ALLOWED_ORIGINS=* must fail closed.');
    }

    public function testDatabaseConfigFactorySeparatesControlTenantPooledAndDirectMaintenance(): void
    {
        if (class_exists(Pgsql::class)) {
            $_ = DatabaseConfigFactory::pdoOptions();
            $connections = DatabaseConfigFactory::make('crm', 'org,access,sales,ext,pg_temp', [
                'DB_PGBOUNCER_HOST' => 'pgbouncer',
                'DB_PGBOUNCER_PORT' => '6432',
                'DB_DIRECT_HOST' => 'postgres',
                'DB_DIRECT_PORT' => '5432',
                'DB_DATABASE' => 'acc_0123456789abcdef0123456789abcdef',
                'DB_USERNAME' => 'crm_core_runtime',
                'DB_CONTROL_DATABASE' => 'flexcrm_control',
                'DB_CONTROL_USERNAME' => 'crm_core_runtime',
                'DB_MIGRATOR_USERNAME' => 'crm_core_migrator',
                'DB_SSLMODE' => 'verify-full',
            ]);
            $disablePreparesKey = Pgsql::ATTR_DISABLE_PREPARES;
        } else {
            // Bare PHP container without ext-pdo_pgsql: exercise the real DatabaseConfigFactory in a child process
            $probe = sprintf(
                'namespace Pdo { final class Pgsql { public const int ATTR_DISABLE_PREPARES = 1004; } } '
                .'namespace { require %s; '
                .'$c = \FlexChassis\Runtime\Database\DatabaseConfigFactory::make("crm", "org,access,sales,ext,pg_temp", ['
                .'"DB_PGBOUNCER_HOST" => "pgbouncer", "DB_PGBOUNCER_PORT" => "6432", "DB_DIRECT_HOST" => "postgres", "DB_DIRECT_PORT" => "5432", '
                .'"DB_DATABASE" => "acc_0123456789abcdef0123456789abcdef", "DB_USERNAME" => "crm_core_runtime", '
                .'"DB_CONTROL_DATABASE" => "flexcrm_control", "DB_CONTROL_USERNAME" => "crm_core_runtime", "DB_MIGRATOR_USERNAME" => "crm_core_migrator", "DB_SSLMODE" => "verify-full"'
                .']); echo json_encode($c, JSON_THROW_ON_ERROR); }',
                var_export($this->repoRoot.'/packages/runtime/src/bootstrap.php', true),
            );
            $res = $this->runCmd([PHP_BINARY, '-r', $probe]);
            self::assertSame(0, $res['code'], $res['stderr']);
            /** @var array<string, array<string, mixed>> $connections */
            $connections = json_decode($res['stdout'], true, 512, JSON_THROW_ON_ERROR);
            $disablePreparesKey = 1004;
        }

        self::assertSame('pgbouncer', $connections['control']['host']);
        self::assertSame(6432, $connections['control']['port']);
        self::assertSame('pgbouncer', $connections['tenant']['host']);
        self::assertSame(6432, $connections['tenant']['port']);
        self::assertSame('postgres', $connections['pgsql_direct']['host']);
        self::assertSame(5432, $connections['pgsql_direct']['port']);
        self::assertSame('crm_core_migrator', $connections['pgsql_direct']['username']);

        foreach (['control', 'tenant', 'pgsql_direct'] as $connName) {
            self::assertSame('verify-full', $connections[$connName]['sslmode']);
            self::assertFalse($connections[$connName]['options'][PDO::ATTR_PERSISTENT]);
            self::assertFalse($connections[$connName]['options'][PDO::ATTR_EMULATE_PREPARES]);
            self::assertTrue($connections[$connName]['options'][$disablePreparesKey]);
        }
    }

    /** @return array<string, mixed> */
    private function parseComposeProject(string $composePath): array
    {
        /** @var array<string, mixed> $parsed */
        $parsed = Yaml::parseFile($composePath);
        $baseDir = dirname($composePath);
        foreach ($parsed['include'] ?? [] as $include) {
            if (!is_array($include)) {
                continue;
            }
            $path = (string) ($include['path'] ?? '');
            if ($path === '') {
                continue;
            }
            $full = str_starts_with($path, '/') ? $path : $baseDir.'/'.$path;
            /** @var array<string, mixed> $fragment */
            $fragment = Yaml::parseFile($full);
            foreach (['services', 'volumes', 'networks'] as $section) {
                if (!isset($fragment[$section]) || !is_array($fragment[$section])) {
                    continue;
                }
                $existing = $parsed[$section] ?? [];
                $parsed[$section] = array_merge(is_array($existing) ? $existing : [], $fragment[$section]);
            }
        }

        return $parsed;
    }

    private function composeProjectText(string $composePath): string
    {
        $raw = (string) file_get_contents($composePath);
        $baseDir = dirname($composePath);
        if (preg_match_all('/^[ \t]*-[ \t]*path:[ \t]*(\S+)[ \t]*$/m', $raw, $matches) < 1) {
            return $raw;
        }
        foreach ($matches[1] as $path) {
            $full = str_starts_with($path, '/') ? $path : $baseDir.'/'.$path;
            $raw .= "\n".(string) file_get_contents($full);
        }

        return $raw;
    }

    private function buildKernelProbeScript(string $vendorAutoload, ?string $shims, string $kernelPath, ?string $cellAutoload = null): string
    {
        $vendorDir = dirname($vendorAutoload);
        $shimLine = $shims !== null ? 'require '.var_export($shims, true).'; ' : '';
        $cellLoader = $cellAutoload !== null ? 'require_once '.var_export($cellAutoload, true).'; ' : '';
        $loader = is_dir('/sova_vendor/composer')
            ? sprintf(
                '%s$sovaPsr4 = require %s; $sovaMap = require %s; '
                .'spl_autoload_register(static function (string $cls) use ($sovaPsr4, $sovaMap): void { '
                .'if (isset($sovaMap[$cls]) && is_file($sovaMap[$cls])) { require_once $sovaMap[$cls]; return; } '
                .'foreach ($sovaPsr4 as $p => $dirs) { if (str_starts_with($cls, $p)) { $rel = str_replace("\\\\", "/", substr($cls, strlen($p))).".php"; foreach ((array)$dirs as $d) { if (is_file($d."/".$rel)) { require_once $d."/".$rel; return; } } } } '
                .'}); ',
                $cellLoader,
                var_export('/sova_vendor/composer/autoload_psr4.php', true),
                var_export('/sova_vendor/composer/autoload_classmap.php', true),
            )
            : $cellLoader.'require_once '.var_export($vendorAutoload, true).'; ';

        $extraFiles = '';
        foreach ([
            $vendorDir.'/laravel/framework/src/Illuminate/Collections/functions.php',
            $vendorDir.'/laravel/framework/src/Illuminate/Collections/helpers.php',
            $vendorDir.'/laravel/framework/src/Illuminate/Support/functions.php',
            $vendorDir.'/laravel/framework/src/Illuminate/Support/helpers.php',
        ] as $f) {
            if (is_file($f)) {
                $extraFiles .= 'require_once '.var_export($f, true).'; ';
            }
        }
        $repoExport = var_export($this->repoRoot, true);

        return sprintf(
            '%s%s%s'
            .'$psr4 = []; foreach (array_merge(glob(%s."/packages/*/composer.json") ?: [], glob(%s."/modules/*/composer.json") ?: [], glob(%s."/modules/*/*/composer.json") ?: []) as $cf) { '
            .'$m = json_decode((string) file_get_contents($cf), true); '
            .'foreach (($m["autoload"]["psr-4"] ?? []) as $p => $paths) { foreach ((array) $paths as $rel) { $psr4[$p][] = rtrim(dirname($cf)."/".trim((string) $rel, "/"), "/")."/"; } } '
            .'} '
            .'spl_autoload_register(static function (string $cls) use ($psr4): void { foreach ($psr4 as $p => $dirs) { if (str_starts_with($cls, $p)) { $rel = str_replace("\\\\", "/", substr($cls, strlen($p))).".php"; foreach ($dirs as $d) { if (is_file($d.$rel)) { require_once $d.$rel; return; } } } } }); '
            .'$c = new %s(); '
            .'$em = new class implements %s { '
            .'  public function create(%s $event): bool { return true; } '
            .'  public function exists(%s $event): bool { return false; } '
            .'  public function forget(%s $event): void {} '
            .'}; '
            .'$sm = new class implements %s { '
            .'  public function create(%s $event, \DateTimeInterface $time): bool { return true; } '
            .'  public function exists(%s $event, \DateTimeInterface $time): bool { return false; } '
            .'}; '
            .'$c->instance(%s::class, $em); '
            .'$c->instance(%s::class, $sm); '
            .'%s::setInstance($c); '
            .'require %s; '
            .'$s = new %s(); '
            .'%s::registerSchedule($s); '
            .'echo json_encode(["always" => property_exists(%s::class, "alwaysOnOneServer") ? %s::$alwaysOnOneServer : true, "events" => array_map(static fn($e) => ['
            .'"name" => $e->description, "cron" => $e->expression, "on_one_server" => $e->onOneServer, '
            .'"without_overlapping" => $e->withoutOverlapping, "ttl" => $e->expiresAt'
            .'], $s->events())], JSON_THROW_ON_ERROR);',
            $loader,
            $shimLine,
            $extraFiles,
            $repoExport,
            $repoExport,
            $repoExport,
            Container::class,
            EventMutex::class,
            Event::class,
            Event::class,
            Event::class,
            SchedulingMutex::class,
            Event::class,
            Event::class,
            EventMutex::class,
            SchedulingMutex::class,
            Container::class,
            var_export($kernelPath, true),
            Schedule::class,
            \App\Console\Kernel::class,
            Schedule::class,
            Schedule::class,
        );
    }

    /** @return array<string, true> */
    private function discoverArtisanCommands(): array
    {
        $commands = [];
        $roots = [$this->repoRoot.'/modules', $this->repoRoot.'/apps', $this->repoRoot.'/packages'];
        foreach ($roots as $root) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $entry) {
                if (!$entry->isFile() || $entry->getExtension() !== 'php') {
                    continue;
                }
                $raw = (string) file_get_contents($entry->getPathname());
                if (preg_match_all('/\$signature\s*=\s*[\'"]([a-z0-9:_-]+)/i', $raw, $m1)) {
                    foreach ($m1[1] as $cmd) {
                        $commands[$cmd] = true;
                    }
                }
                if (preg_match_all('/Artisan::command\(\s*[\'"]([a-z0-9:_-]+)/i', $raw, $m2)) {
                    foreach ($m2[1] as $cmd) {
                        $commands[$cmd] = true;
                    }
                }
            }
        }
        return $commands;
    }

    /**
     * @param list<string> $cmd
     * @param array<string, string>|null $env
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runCmd(array $cmd, ?array $env = null): array
    {
        $mergedEnv = $env === null ? null : array_merge(getenv(), $env);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repoRoot, $mergedEnv);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($proc), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /** @param array<string, string> $files */
    private function writeUstarArchive(string $tarPath, array $files): void
    {
        $fh = fopen($tarPath, 'wb');
        self::assertIsResource($fh);
        try {
            foreach ($files as $name => $content) {
                $size = strlen($content);
                $header = str_pad($name, 100, "\0")
                    .str_pad('0000644', 8, "\0")
                    .str_pad('0000000', 8, "\0")
                    .str_pad('0000000', 8, "\0")
                    .str_pad(sprintf('%011o', $size), 12, "\0")
                    .str_pad(sprintf('%011o', 1700000000), 12, "\0")
                    .'        '
                    .'0'
                    .str_repeat("\0", 100)
                    ."ustar\0"
                    .'00'
                    .str_repeat("\0", 32)
                    .str_repeat("\0", 32)
                    .str_repeat("\0", 8)
                    .str_repeat("\0", 8)
                    .str_repeat("\0", 155)
                    .str_repeat("\0", 12);
                $sum = 0;
                for ($i = 0; $i < 512; $i++) {
                    $sum += ord($header[$i]);
                }
                $header = substr_replace($header, sprintf("%06o\0 ", $sum), 148, 8);
                fwrite($fh, $header);
                if ($size > 0) {
                    fwrite($fh, $content);
                    $rem = $size % 512;
                    if ($rem !== 0) {
                        fwrite($fh, str_repeat("\0", 512 - $rem));
                    }
                }
            }
            fwrite($fh, str_repeat("\0", 1024));
        } finally {
            fclose($fh);
        }
    }
}
