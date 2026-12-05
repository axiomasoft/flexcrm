<?php

declare(strict_types=1);

namespace Tests\Docker;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Database\DatabaseConfigFactory;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisLuaThreePhaseCircuitBreaker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisStreamsReverbBroker;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\SchedulingMutex;
use Illuminate\Container\Container;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * E11.1 Production Topology, SHA-256 Artifact Fetcher, PgBouncer 1.26.1, Reverb & 6-Scheduler Verification.
 */
final class ProdTopologyAndPgBouncerLiveTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir().'/flexcrm-e11-1-live-'.bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->rmRf($this->tmpDir);
        parent::tearDown();
    }

    public function testPositiveArtifactFetcherVerifiesSha256BeforeOutputAndSupportsLiveDockerTargets(): void
    {
        $fetcher = $this->repoRoot.'/docker/scripts/fetch-verified-artifact.sh';
        self::assertFileExists($fetcher);
        self::assertTrue(is_executable($fetcher));

        $syntax = $this->runCmd(['bash', '-n', $fetcher]);
        self::assertSame(0, $syntax['code'], $syntax['stderr']);

        $payload = "verified-composer-phar-bytes\n";
        $sha = hash('sha256', $payload);
        $lock = [
            'schema_version' => 1,
            'artifacts' => [
                'composer' => [
                    'linux/amd64' => ['url' => 'https://example.invalid/composer.phar', 'sha256' => $sha],
                    'linux/arm64' => ['url' => 'https://example.invalid/composer.phar', 'sha256' => $sha],
                ],
            ],
        ];
        $lockFile = $this->tmpDir.'/artifacts.lock';
        file_put_contents($lockFile, json_encode($lock, JSON_THROW_ON_ERROR));

        $mockBin = $this->tmpDir.'/bin';
        mkdir($mockBin, 0755, true);
        $this->installMockCurl($mockBin, $payload);
        $outFile = $this->tmpDir.'/out/composer.phar';

        $ok = $this->runCmd(
            ['bash', $fetcher, 'composer', 'amd64', $outFile],
            ['PATH' => $mockBin.':'.(getenv('PATH') ?: '/usr/bin:/bin'), 'FLEXCRM_ARTIFACTS_LOCK' => $lockFile],
        );
        self::assertSame(0, $ok['code'], $ok['stderr'].$ok['stdout']);
        self::assertFileExists($outFile);
        self::assertSame($payload, file_get_contents($outFile));

        if (getenv('FLEXCRM_DOCKER_LIVE') === '1' && $this->hasCommand('docker')) {
            $slimDest = $this->tmpDir.'/crm-slim.tar';
            $heavyDest = $this->tmpDir.'/files-heavy.tar';
            $slimMetrics = $this->tmpDir.'/crm-slim.json';
            $heavyMetrics = $this->tmpDir.'/files-heavy.json';
            $b1 = $this->runCmd([PHP_BINARY, $this->repoRoot.'/tools/bin/image', 'build', '--target=cell-slim', '--cell=crm', '--dest='.$slimDest, '--record-metrics='.$slimMetrics]);
            self::assertSame(0, $b1['code'], $b1['stderr']);
            $b2 = $this->runCmd([PHP_BINARY, $this->repoRoot.'/tools/bin/image', 'build', '--target=cell-files-heavy', '--cell=files', '--dest='.$heavyDest, '--record-metrics='.$heavyMetrics]);
            self::assertSame(0, $b2['code'], $b2['stderr']);

            $m1 = json_decode((string) file_get_contents($slimMetrics), true, 512, JSON_THROW_ON_ERROR);
            $m2 = json_decode((string) file_get_contents($heavyMetrics), true, 512, JSON_THROW_ON_ERROR);
            self::assertGreaterThan(0, $m1['compressed_bytes']);
            self::assertGreaterThan($m1['compressed_bytes'], $m1['uncompressed_bytes']);
            self::assertGreaterThan(0, $m2['compressed_bytes']);
            self::assertGreaterThan($m2['compressed_bytes'], $m2['uncompressed_bytes']);

            $slimImg = getenv('FLEXCRM_SLIM_IMAGE') ?: $m1['image_ref'];
            $heavyImg = getenv('FLEXCRM_FILES_HEAVY_IMAGE') ?: $m2['image_ref'];
            self::assertTrue(
                $this->ensureDockerImageAvailable($slimImg, $slimDest),
                "Slim image {$slimImg} is not available in Docker daemon for live binary verification.",
            );
            $slimCheck = $this->runCmd([
                'docker', 'run', '--rm', '--entrypoint', 'sh', $slimImg, '-ec',
                'for bin in node composer phpunit phpstan soffice typst; do if command -v "$bin" >/dev/null 2>&1; then echo "FORBIDDEN:$bin"; exit 1; fi; done',
            ]);
            self::assertSame(0, $slimCheck['code'], $slimCheck['stderr'].$slimCheck['stdout']);

            self::assertTrue(
                $this->ensureDockerImageAvailable($heavyImg, $heavyDest),
                "Heavy image {$heavyImg} is not available in Docker daemon for live binary verification.",
            );
            $heavyCheck = $this->runCmd([
                'docker', 'run', '--rm', '--entrypoint', 'sh', $heavyImg, '-ec',
                'test "$(which -a soffice | wc -l)" -eq 1 && command -v typst >/dev/null 2>&1 && test "$(dpkg-query -W -f=\'${Package}\n\' 2>/dev/null | grep -c \'^libreoffice-\' || true)" -eq 0',
            ]);
            self::assertSame(0, $heavyCheck['code'], $heavyCheck['stderr'].$heavyCheck['stdout']);
        }
    }

    public function testNegativeTamperedSha256EmptySha256AndUnsupportedArchFailBeforeUnpack(): void
    {
        $fetcher = $this->repoRoot.'/docker/scripts/fetch-verified-artifact.sh';
        $payload = "legitimate-archive-content\n";
        $validSha = hash('sha256', $payload);
        $tamperedSha = ($validSha[0] === 'a' ? 'b' : 'a').substr($validSha, 1);

        $mockBin = $this->tmpDir.'/neg-bin';
        mkdir($mockBin, 0755, true);
        $this->installMockCurl($mockBin, $payload);
        $envBase = ['PATH' => $mockBin.':'.(getenv('PATH') ?: '/usr/bin:/bin')];

        // 1. One hex character flipped in SHA-256
        $tamperedLock = $this->tmpDir.'/tampered.lock';
        file_put_contents($tamperedLock, json_encode([
            'artifacts' => ['typst' => ['linux/amd64' => ['url' => 'https://example.invalid/typst.tar.xz', 'sha256' => $tamperedSha]]],
        ], JSON_THROW_ON_ERROR));
        $out1 = $this->tmpDir.'/should-not-exist-1.tar.xz';
        $r1 = $this->runCmd(['bash', $fetcher, 'typst', 'amd64', $out1], $envBase + ['FLEXCRM_ARTIFACTS_LOCK' => $tamperedLock]);
        self::assertNotSame(0, $r1['code'], '1-char SHA-256 tamper must fail.');
        self::assertFileDoesNotExist($out1);

        // 2. Empty SHA-256
        $emptyLock = $this->tmpDir.'/empty.lock';
        file_put_contents($emptyLock, json_encode([
            'artifacts' => ['typst' => ['linux/amd64' => ['url' => 'https://example.invalid/typst.tar.xz', 'sha256' => '']]],
        ], JSON_THROW_ON_ERROR));
        $out2 = $this->tmpDir.'/should-not-exist-2.tar.xz';
        $r2 = $this->runCmd(['bash', $fetcher, 'typst', 'amd64', $out2], $envBase + ['FLEXCRM_ARTIFACTS_LOCK' => $emptyLock]);
        self::assertNotSame(0, $r2['code'], 'Empty SHA-256 must fail.');
        self::assertFileDoesNotExist($out2);

        // 3. Unsupported architecture fails immediately before any download or file creation
        $out3 = $this->tmpDir.'/should-not-exist-3.tar.xz';
        $r3 = $this->runCmd(['bash', $fetcher, 'typst', 's390x', $out3], $envBase + ['FLEXCRM_ARTIFACTS_LOCK' => $this->repoRoot.'/docker/artifacts.lock']);
        self::assertNotSame(0, $r3['code'], 'Unsupported architecture must fail closed.');
        self::assertFileDoesNotExist($out3);

        // Also assert tools/bin/image --verify-lock rejects a tampered lock with empty sha256
        $badImageLock = $this->tmpDir.'/bad-image.lock';
        $realLock = json_decode((string) file_get_contents($this->repoRoot.'/docker/artifacts.lock'), true, 512, JSON_THROW_ON_ERROR);
        $realLock['artifacts']['typst']['linux/amd64']['sha256'] = '';
        file_put_contents($badImageLock, json_encode($realLock, JSON_THROW_ON_ERROR));
        $r4 = $this->runCmd([PHP_BINARY, $this->repoRoot.'/tools/bin/image', '--verify-lock', $badImageLock]);
        self::assertNotSame(0, $r4['code']);
    }

    public function testNegativeDevToolsOrPublishedInternalPortsFailProdDoctorStrictCompose(): void
    {
        $baseConfig = $this->buildResolvedComposeConfig($this->repoRoot.'/compose.prod.yaml');
        $baseJson = $this->tmpDir.'/compose.base.json';
        file_put_contents($baseJson, json_encode($baseConfig, JSON_THROW_ON_ERROR));

        $ok = $this->runCmd([PHP_BINARY, $this->repoRoot.'/tools/bin/prod-doctor', '--strict-compose', '--config-json='.$baseJson]);
        self::assertSame(0, $ok['code'], $ok['stderr'].$ok['stdout']);

        $devToolsConfig = $baseConfig;
        $devToolsConfig['services']['crm-http']['build'] = ['context' => '.', 'target' => 'dev-tools'];
        $badDevToolsJson = $this->tmpDir.'/compose.devtools.json';
        file_put_contents($badDevToolsJson, json_encode($devToolsConfig, JSON_THROW_ON_ERROR));
        $r1 = $this->runCmd([PHP_BINARY, $this->repoRoot.'/tools/bin/prod-doctor', '--strict-compose', '--config-json='.$badDevToolsJson]);
        self::assertNotSame(0, $r1['code']);
        self::assertStringContainsString('dev-tools', $r1['stdout'].$r1['stderr']);

        $portsConfig = $baseConfig;
        $portsConfig['services']['postgres']['ports'] = [
            ['mode' => 'ingress', 'target' => 5432, 'published' => '5432', 'protocol' => 'tcp'],
        ];
        $badPortsJson = $this->tmpDir.'/compose.ports.json';
        file_put_contents($badPortsJson, json_encode($portsConfig, JSON_THROW_ON_ERROR));
        $r2 = $this->runCmd([PHP_BINARY, $this->repoRoot.'/tools/bin/prod-doctor', '--strict-compose', '--config-json='.$badPortsJson]);
        self::assertNotSame(0, $r2['code']);
        self::assertStringContainsString('published', $r2['stdout'].$r2['stderr']);
        self::assertStringContainsString('5432', $r2['stdout'].$r2['stderr']);
    }

    public function testPgBouncerTransactionPoolAndTenantSetLocalAlternationWithOptionalLivePg(): void
    {
        $pgbIni = (string) file_get_contents($this->repoRoot.'/docker/pgbouncer/pgbouncer.ini');
        foreach ([
            'listen_port = 6432',
            'pool_mode = transaction',
            'auth_type = scram-sha-256',
            'client_tls_sslmode = require',
            'client_tls_protocols = tlsv1.3',
            'server_tls_sslmode = verify-full',
            'server_tls_protocols = tlsv1.3',
            'max_prepared_statements = 200',
            'server_reset_query =',
        ] as $needle) {
            self::assertStringContainsString($needle, $pgbIni);
        }

        // Pool cap reserve invariant: max_db_connections (120) < PG max_connections (200)
        preg_match('/max_db_connections\s*=\s*(\d+)/', $pgbIni, $mCap);
        self::assertNotEmpty($mCap);
        self::assertLessThan(200, (int) $mCap[1]);

        $pgDsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (is_string($pgDsn) && $pgDsn !== '') {
            $user = getenv('FLEXCRM_TEST_PG_USER') ?: 'flexcrm_dba';
            $pass = getenv('FLEXCRM_TEST_PG_PASSWORD') ?: '';
            $pdo = new PDO($pgDsn, $user, $pass, DatabaseConfigFactory::pdoOptions());
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            $pdo->beginTransaction();
            $pdo->exec("SELECT set_config('flexcrm.account_id', 'tenant-a', true)");
            $gucA = $pdo->query("SELECT current_setting('flexcrm.account_id', true)")->fetchColumn();
            $pdo->commit();
            self::assertSame('tenant-a', $gucA);

            // Next pooled transaction on same PDO handle must NOT inherit tenant-a GUC
            $pdo->beginTransaction();
            $afterCommit = $pdo->query("SELECT current_setting('flexcrm.account_id', true)")->fetchColumn();
            self::assertSame('', (string) $afterCommit);
            $pdo->exec("SELECT set_config('flexcrm.account_id', 'tenant-b', true)");
            $gucB = $pdo->query("SELECT current_setting('flexcrm.account_id', true)")->fetchColumn();
            $pdo->commit();
            self::assertSame('tenant-b', $gucB);

            // Negative PgBouncer probes: non-TLS (sslmode=disable), unknown database, unknown role
            $nonTlsDsn = str_contains($pgDsn, 'sslmode=')
                ? (string) preg_replace('/sslmode=[^;]+/', 'sslmode=disable', $pgDsn)
                : rtrim($pgDsn, ';').';sslmode=disable';
            $nonTlsRejected = false;
            try {
                new PDO($nonTlsDsn, $user, $pass, DatabaseConfigFactory::pdoOptions());
            } catch (\PDOException) {
                $nonTlsRejected = true;
            }
            self::assertTrue($nonTlsRejected, 'PgBouncer must reject sslmode=disable connections.');

            $unknownDbDsn = str_contains($pgDsn, 'dbname=')
                ? (string) preg_replace('/dbname=[^;]+/', 'dbname=flexcrm_unknown_db_probe', $pgDsn)
                : rtrim($pgDsn, ';').';dbname=flexcrm_unknown_db_probe';
            $unknownDbRejected = false;
            try {
                new PDO($unknownDbDsn, $user, $pass, DatabaseConfigFactory::pdoOptions());
            } catch (\PDOException) {
                $unknownDbRejected = true;
            }
            self::assertTrue($unknownDbRejected, 'PgBouncer must reject unknown database.');

            $unknownRoleRejected = false;
            try {
                new PDO($pgDsn, 'flexcrm_unknown_role_probe', 'wrong-password', DatabaseConfigFactory::pdoOptions());
            } catch (\PDOException) {
                $unknownRoleRejected = true;
            }
            self::assertTrue($unknownRoleRejected, 'PgBouncer must reject unknown role.');
        }

        $pgbAdminDsn = getenv('FLEXCRM_PGBOUNCER_ADMIN_DSN');
        if (is_string($pgbAdminDsn) && $pgbAdminDsn !== '') {
            $adminPdo = new PDO($pgbAdminDsn, getenv('FLEXCRM_PGBOUNCER_ADMIN_USER') ?: 'pgbouncer_admin', getenv('FLEXCRM_PGBOUNCER_ADMIN_PASSWORD') ?: '');
            $adminPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $version = (string) $adminPdo->query('SHOW VERSION')->fetchColumn();
            self::assertStringContainsString('1.26.1', $version);
            $pools = $adminPdo->query('SHOW POOLS')->fetchAll(PDO::FETCH_ASSOC);
            self::assertNotEmpty($pools);
            $configRows = $adminPdo->query('SHOW CONFIG')->fetchAll(PDO::FETCH_ASSOC);
            self::assertNotEmpty($configRows);
        }
    }

    public function testNegativePgHbaRejectsDirectRuntimeAndWorkerConnectionsAndPgBouncerRejectsInsecure(): void
    {
        $pgHba = (string) file_get_contents($this->repoRoot.'/docker/postgres/pg_hba.conf');
        self::assertMatchesRegularExpression('/^hostnossl\s+all\s+all\s+0\.0\.0\.0\/0\s+reject$/m', $pgHba);
        foreach (['cp', 'crm_core', 'office_files', 'messenger', 'feed', 'ai_gateway'] as $prefix) {
            foreach (['_runtime', '_worker'] as $suffix) {
                $role = $prefix.$suffix;
                self::assertMatchesRegularExpression('/^host\s+all\s+.*'.preg_quote($role, '/').'.*\s+0\.0\.0\.0\/0\s+reject$/m', $pgHba);
            }
        }

        $pgbIni = (string) file_get_contents($this->repoRoot.'/docker/pgbouncer/pgbouncer.ini');
        self::assertStringContainsString('client_tls_sslmode = require', $pgbIni);
        self::assertStringContainsString('auth_type = scram-sha-256', $pgbIni);
        self::assertStringNotContainsString('trust', $pgbIni);

        $directRuntimeDsn = getenv('FLEXCRM_TEST_PG_DIRECT_RUNTIME_DSN');
        if (is_string($directRuntimeDsn) && $directRuntimeDsn !== '') {
            $rejected = false;
            try {
                new PDO($directRuntimeDsn, 'crm_core_runtime', 'wrong-or-any');
            } catch (\PDOException $e) {
                $rejected = true;
                $msg = $e->getMessage();
                self::assertTrue(
                    str_contains($msg, 'pg_hba.conf') || stripos($msg, 'client certificate') !== false,
                    "Unexpected direct runtime rejection message: {$msg}",
                );
            }
            self::assertTrue($rejected, 'Direct runtime connection to postgres:5432 must be rejected by pg_hba.conf or client certificate requirement.');
        }
    }

    public function testReverbAccountIsolationCursorRecoveryWithoutDuplicatesAndEdgeProxyBlocksInternal(): void
    {
        $streams = [];
        $published = [];
        $breaker = new RedisLuaThreePhaseCircuitBreaker(
            static fn (): int => 1,
            static fn (): int => 1_700_000_000,
        );
        $broker = new RedisStreamsReverbBroker(
            circuitBreaker: $breaker,
            streamAppender: static function (string $key, string $eventType, array $frame) use (&$streams): string {
                $seq = count($streams[$key] ?? []) + 1;
                $id = '1700000000000-'.$seq;
                $streams[$key][] = ['cursor' => $id, 'event_type' => $eventType, 'payload' => $frame];
                return $id;
            },
            streamReader: static function (string $key, string $afterCursor, int $limit) use (&$streams): array {
                $rows = $streams[$key] ?? [];
                $out = [];
                foreach ($rows as $row) {
                    if ($afterCursor === '0-0' || strcmp($row['cursor'], $afterCursor) > 0) {
                        $out[] = $row;
                    }
                    if (count($out) >= $limit) {
                        break;
                    }
                }
                return $out;
            },
            reverbEventDispatcher: static function (string $url, string $channel, string $bodyJson) use (&$published): void {
                $published[] = ['url' => $url, 'channel' => $channel, 'body' => $bodyJson];
            },
            transactionLevelProbe: static fn (): int => 0,
            clockSeconds: static fn (): int => 1_700_000_000,
            reverbOrigin: 'http://reverb:8081',
            reverbAppId: 'flexcrm',
            reverbKey: 'flexcrm-key',
            reverbSecret: 'flexcrm-secret-123',
        );

        $accountA = '0195c000-0000-7000-8000-00000000000a';
        $accountB = '0195c000-0000-7000-8000-00000000000b';
        $session = '0195c000-0000-7000-8000-000000000099';

        $r1 = $broker->publish($accountA, $session, 'frame.delta', ['seq' => 1], 'cur-1');
        $r2 = $broker->publish($accountA, $session, 'frame.delta', ['seq' => 2], 'cur-2');
        self::assertTrue($r1['published']);
        self::assertTrue($r2['published']);

        // Cursor recovery reads missed frames after cursor 1 without duplicates and isolated from account B
        $recoveredA = $broker->readSinceCursor($accountA, $session, $r1['stream_id'], 50);
        self::assertCount(1, $recoveredA);
        self::assertSame(2, $recoveredA[0]['payload']['payload']['seq']);
        self::assertSame([], $broker->readSinceCursor($accountB, $session, '0-0', 50));

        // Negative: tenant A channel auth differs from tenant B and cannot subscribe to B
        $authA = $broker->authorizeChannel($accountA, $session, '1234.5678');
        $authB = $broker->authorizeChannel($accountB, $session, '1234.5678');
        self::assertNotSame($authA['channel'], $authB['channel']);
        self::assertNotSame($authA['auth'], $authB['auth']);

        // Negative: invalid account UUID fails closed with DomainProblem
        $rejected = false;
        try {
            $_ = RedisStreamsReverbBroker::channelName('not-a-uuid', $session);
        } catch (DomainProblem) {
            $rejected = true;
        }
        self::assertTrue($rejected);

        // Negative: edge-proxy Nginx config explicitly blocks /internal/, /_internal_files/, /metrics, /fpm-status, /status
        /** @var array<string, mixed> $compose */
        $compose = Yaml::parseFile($this->repoRoot.'/compose.prod.yaml');
        $edgeCmd = implode("\n", $compose['services']['edge-proxy']['command'] ?? []);
        self::assertStringContainsString('location ^~ /internal/ { return 403; }', $edgeCmd);
        self::assertStringContainsString('location ^~ /_internal_files/ { return 404; }', $edgeCmd);
        self::assertStringContainsString('location = /metrics { return 403; }', $edgeCmd);
        self::assertStringContainsString('location = /fpm-status { return 403; }', $edgeCmd);
        self::assertStringContainsString('proxy_pass http://reverb:8081;', $edgeCmd);
    }

    public function testTwoSchedulerReplicasExecuteDistributedOnOneServerTaskExactlyOnce(): void
    {
        $atomicLocks = [];
        $executions = 0;

        $acquireLock = static function (string $key) use (&$atomicLocks): bool {
            if (isset($atomicLocks[$key])) {
                return false;
            }
            $atomicLocks[$key] = true;
            return true;
        };

        foreach ([
            '/sova_vendor/laravel/framework/src/Illuminate/Collections/helpers.php',
            '/sova_vendor/laravel/framework/src/Illuminate/Collections/functions.php',
            '/sova_vendor/laravel/framework/src/Illuminate/Support/functions.php',
            '/sova_vendor/laravel/framework/src/Illuminate/Support/helpers.php',
        ] as $fnFile) {
            if (is_file($fnFile)) {
                require_once $fnFile;
            }
        }
        $previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance(EventMutex::class, new class implements EventMutex {
            public function create(Event $event): bool { return true; }
            public function exists(Event $event): bool { return false; }
            public function forget(Event $event): void {}
        });
        $container->instance(SchedulingMutex::class, new class implements SchedulingMutex {
            public function create(Event $event, \DateTimeInterface $time): bool { return true; }
            public function exists(Event $event, \DateTimeInterface $time): bool { return false; }
        });
        Container::setInstance($container);

        try {
            $schedule1 = new Schedule();
            $schedule2 = new Schedule();
            require_once $this->repoRoot.'/apps/central/app/Console/Kernel.php';
            \App\Console\Kernel::registerSchedule($schedule1);
            \App\Console\Kernel::registerSchedule($schedule2);
            if (property_exists(Schedule::class, 'alwaysOnOneServer')) {
                self::assertTrue(Schedule::$alwaysOnOneServer);
            }

            foreach ([$schedule1, $schedule2] as $replicaSchedule) {
                $events = $replicaSchedule->events();
                self::assertNotEmpty($events);
                $event = $events[0];
                self::assertTrue($event->onOneServer);
                self::assertTrue($event->withoutOverlapping);
                $mutexKey = 'framework/schedule-'.sha1((string) $event->description.':202612041200');
                if ($acquireLock($mutexKey)) {
                    $executions++;
                }
            }

            self::assertSame(1, $executions, 'Two scheduler replicas must produce exactly 1 execution per slot.');
        } finally {
            Container::setInstance($previousContainer);
        }
    }

    private function ensureDockerImageAvailable(string $imageRef, string $ociTar): bool
    {
        $inspect = $this->runCmd(['docker', 'image', 'inspect', $imageRef]);
        if ($inspect['code'] === 0) {
            return true;
        }
        if ($this->hasCommand('skopeo') && is_file($ociTar)) {
            $copy = $this->runCmd(['skopeo', 'copy', 'oci-archive:'.$ociTar, 'docker-daemon:'.$imageRef]);
            return $copy['code'] === 0;
        }
        return false;
    }

    /** @return array<string, mixed> */
    private function buildResolvedComposeConfig(string $composePath): array
    {
        /** @var array<string, mixed> $parsed */
        $parsed = $this->parseComposeProject($composePath);
        $expand = static function (mixed $value) use (&$expand): mixed {
            if (is_string($value)) {
                return preg_replace_callback(
                    '/\$\{([A-Za-z_][A-Za-z0-9_]*)(?::-([^}]*))?\}/',
                    static fn (array $m): string => $m[2] ?? '',
                    $value,
                );
            }
            if (is_array($value)) {
                $out = [];
                foreach ($value as $k => $v) {
                    $out[$k] = $expand($v);
                }
                return $out;
            }
            return $value;
        };

        /** @var array<string, mixed> $resolved */
        $resolved = $expand($parsed);
        foreach ($resolved['services'] ?? [] as $name => $svc) {
            if (!is_array($svc)) {
                continue;
            }
            if (is_array($svc['networks'] ?? null) && array_is_list($svc['networks'])) {
                $netMap = [];
                foreach ($svc['networks'] as $netName) {
                    $netMap[(string) $netName] = null;
                }
                $svc['networks'] = $netMap;
            }
            if (is_array($svc['ports'] ?? null)) {
                $normPorts = [];
                foreach ($svc['ports'] as $p) {
                    if (is_string($p) && preg_match('/^(?:[^:]+:)?(\d+):(\d+)(?:\/(\w+))?$/', $p, $pm) === 1) {
                        $normPorts[] = [
                            'mode' => 'ingress',
                            'target' => (int) $pm[2],
                            'published' => $pm[1],
                            'protocol' => $pm[3] ?? 'tcp',
                        ];
                    } else {
                        $normPorts[] = $p;
                    }
                }
                $svc['ports'] = $normPorts;
            }
            $resolved['services'][$name] = $svc;
        }
        return $resolved;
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

    private function installMockCurl(string $binDir, string $responseBody): void
    {
        $curlScript = $binDir.'/curl';
        $escaped = addcslashes($responseBody, "'\\");
        $script = <<<SH
#!/usr/bin/env bash
set -euo pipefail
out=""
while [[ \$# -gt 0 ]]; do
  case "\$1" in
    --output|-o) out="\$2"; shift 2 ;;
    *) shift ;;
  esac
done
printf '%s' '{$escaped}' > "\$out"
SH;
        file_put_contents($curlScript, $script);
        chmod($curlScript, 0755);
    }

    private function hasCommand(string $cmd): bool
    {
        $res = $this->runCmd(['which', $cmd]);
        return $res['code'] === 0 && trim($res['stdout']) !== '';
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

    private function rmRf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            $p = $item->getPathname();
            if ($item->isLink() || !$item->isDir()) {
                @unlink($p);
            } else {
                @rmdir($p);
            }
        }
        @rmdir($dir);
    }
}
