<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Qualification;

use FlexCrm\Qualification\PoisonQualificationController;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * E11.2 Two-Stage Live PHP 8.6 FPM Poison Replacement Qualification Suite (ADR-N36, CF-20, S16, S18).
 *
 * Stage A (`pm.max_requests=1`, `pm.max_children=1`):
 *   Proves strict tenant A -> B isolation, distinct child identity `(pid, proc_start_time)` per request,
 *   preserved master PID, and correctness across `ok`, `tenant_error` (403), `stream`, and `download`.
 *
 * Stage B (`pm.max_requests` in `950..1050`, `pm.max_children=1`):
 *   Proves healthy child reuse for `A -> B -> A`, physical child termination via real `axiomasoft/tenant`
 *   `ProcessBoundary::stop()` (SIGKILL observed in `/proc/<pid>/stat` and FPM master log) for both
 *   `poison_before_headers` and `poison_after_stream`, preserved master PID, zero post-poison effects,
 *   clean tenant B isolation on replacement children, real A/B benchmarks, and `prod-doctor` admission.
 */
final class FpmPoisonReplacementTest extends TestCase
{
    private string $repoRoot;

    private string $tmpDir;

    /** @var list<array{proc: resource, pipes: array<int, resource>}> */
    private array $runningMasters = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
        require_once $this->repoRoot.'/docker/qualification/PoisonQualificationController.php';
        $this->tmpDir = sys_get_temp_dir().'/flexcrm-fpm-qual-'.bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0755, true);
        chmod($this->tmpDir, 0755);
    }

    protected function tearDown(): void
    {
        foreach ($this->runningMasters as $entry) {
            $status = proc_get_status($entry['proc']);
            if ($status['running']) {
                proc_terminate($entry['proc'], 3); // SIGQUIT for graceful FPM master shutdown
                $deadline = hrtime(true) + 2_000_000_000;
                while (hrtime(true) < $deadline) {
                    if (!proc_get_status($entry['proc'])['running']) {
                        break;
                    }
                    usleep(10_000);
                }
                if (proc_get_status($entry['proc'])['running']) {
                    proc_terminate($entry['proc'], 9);
                }
            }
            foreach ($entry['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($entry['proc']);
        }
        $this->runningMasters = [];
        $this->rmRf($this->tmpDir);
        parent::tearDown();
    }

    public function testStageAStrictMaxRequestsOneIsolatesTenantsAAndB(): void
    {
        $stageA = $this->runStageAQualification($this->tmpDir.'/stage-a');

        self::assertTrue($stageA['passed']);
        self::assertTrue($stageA['fpm_tt_verified']);
        self::assertSame(1, $stageA['pm_max_children']);
        self::assertSame(1, $stageA['effective_pm_max_requests']);
        self::assertTrue($stageA['master_pid_preserved']);
        self::assertGreaterThan(0, $stageA['master_pid']);
        self::assertGreaterThanOrEqual(5, $stageA['distinct_child_count']);
        self::assertSame(403, $stageA['client_observed_statuses']['tenant_error']);
        self::assertSame(200, $stageA['client_observed_statuses']['stream']);
        self::assertSame(200, $stageA['client_observed_statuses']['download']);
    }

    public function testStageBReusePoolKillsPoisonedChildPhysicallyAndIsolatesTenantB(): void
    {
        $stageA = $this->runStageAQualification($this->tmpDir.'/ab-stage-a');
        self::assertTrue($stageA['passed']);

        $stageB = $this->runStageBQualification($this->tmpDir.'/ab-stage-b');
        self::assertTrue($stageB['passed']);
        self::assertTrue($stageB['fpm_tt_verified']);
        self::assertSame(1, $stageB['pm_max_children']);
        self::assertGreaterThanOrEqual(950, $stageB['effective_pm_max_requests']);
        self::assertLessThanOrEqual(1050, $stageB['effective_pm_max_requests']);
        self::assertTrue($stageB['healthy_reuse_verified']);
        self::assertTrue($stageB['poisoned_pid_terminated']);
        self::assertTrue($stageB['master_pid_preserved']);
        self::assertSame(0, $stageB['post_poison_effect_count']);
        self::assertTrue($stageB['poison_before_headers']['fpm_master_signal9_logged']);
        self::assertTrue($stageB['poison_after_stream']['fpm_master_signal9_logged']);
        self::assertTrue($stageB['poison_after_stream']['headers_sent_before_poison']);

        // Measure identical A/B workload on live FPM pools (S18)
        $benchRequests = 16;
        $benchA = $this->runBenchmarkWorkload($this->tmpDir.'/bench-stage-a', 1, $benchRequests);
        $benchB = $this->runBenchmarkWorkload($this->tmpDir.'/bench-stage-b', $stageB['effective_pm_max_requests'], $benchRequests);

        self::assertGreaterThan(0.0, $benchA['p95_ms']);
        self::assertGreaterThan(0.0, $benchA['p99_ms']);
        self::assertGreaterThan(0.0, $benchA['rps']);
        self::assertGreaterThan(0.0, $benchA['rss_mib']);
        self::assertGreaterThanOrEqual($benchRequests - 1, $benchA['child_replacements']);

        self::assertGreaterThan(0.0, $benchB['p95_ms']);
        self::assertGreaterThan(0.0, $benchB['p99_ms']);
        self::assertGreaterThan(0.0, $benchB['rps']);
        self::assertGreaterThan(0.0, $benchB['rss_mib']);
        self::assertSame(0, $benchB['child_replacements']);

        $tuple = $this->resolveExpectedTuple();
        $receipt = [
            'schema_version' => 1,
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'platform' => $tuple['platform'],
            'image_digest' => $tuple['image_digest'],
            'axiomasoft_tenant_ref' => $tuple['axiomasoft_tenant_ref'],
            'pool_template_sha256' => $tuple['pool_template_sha256'],
            'host_primitive' => $tuple['host_primitive'],
            'effective_pm_max_requests' => $stageB['effective_pm_max_requests'],
            'stage_a' => $stageA,
            'stage_b' => $stageB,
            'benchmarks' => [
                'workload' => [
                    'requests_per_stage' => $benchRequests,
                    'mix' => 'alternating tenant-a/tenant-b ok requests',
                    'pm_max_children' => 1,
                    'php_version' => PHP_VERSION,
                    'sapi' => 'fpm-fcgi',
                    'environment' => php_uname('s').' '.php_uname('m'),
                ],
                'stage_a' => $benchA,
                'stage_b' => $benchB,
            ],
        ];

        $outEnv = getenv('FPM_QUALIFICATION_OUT');
        $receiptPath = (is_string($outEnv) && trim($outEnv) !== '')
            ? trim($outEnv)
            : $this->tmpDir.'/fpm-qualification.json';
        $receiptDir = dirname($receiptPath);
        if (!is_dir($receiptDir)) {
            mkdir($receiptDir, 0755, true);
        }
        file_put_contents($receiptPath, json_encode($receipt, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n");

        // Positive admission gate: prod-doctor accepts valid qualification receipt
        $admit = $this->runCmd([
            PHP_BINARY,
            $this->repoRoot.'/tools/bin/prod-doctor',
            '--verify-fpm-qualification='.$receiptPath,
            '--json',
        ]);
        self::assertSame(0, $admit['code'], "prod-doctor must accept valid Stage B receipt:\n".$admit['stdout'].$admit['stderr']);
        $admitReport = json_decode($admit['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($admitReport['ok'] ?? false);
        self::assertSame('qualified-reuse', $admitReport['checks']['fpm_admission_mode'] ?? null);
        self::assertTrue($admitReport['checks']['fpm_tt_verified'] ?? false);

        // Positive entrypoint check: qualified-reuse with valid receipt yields jittered [950..1050]
        $entryConf = $this->tmpDir.'/entry-reuse.conf';
        $entry = $this->runCmd(
            ['bash', $this->repoRoot.'/docker/php/fpm-entrypoint.sh'],
            [
                'FPM_POOL_PROFILE' => 'qualified-reuse',
                'FPM_QUALIFICATION_RECEIPT' => $receiptPath,
                'FPM_POOL_TEMPLATE' => $this->repoRoot.'/docker/php/fpm-pool.conf.tmpl',
                'FPM_COMPOSER_LOCK_PATH' => $this->repoRoot.'/apps/crm/composer.lock',
                'FPM_EFFECTIVE_CONF' => $entryConf,
                'FPM_PID_FILE' => $this->tmpDir.'/entry.pid',
                'FPM_ERROR_LOG' => $this->tmpDir.'/entry.log',
                'FPM_LISTEN' => $this->tmpDir.'/entry.sock',
                'FPM_MAX_CHILDREN' => '1',
                'FPM_ENTRYPOINT_RENDER_ONLY' => '1',
            ],
        );
        self::assertSame(0, $entry['code'], "fpm-entrypoint.sh qualified-reuse failed:\n".$entry['stdout'].$entry['stderr']);
        $rendered = (string) file_get_contents($entryConf);
        self::assertSame(1, preg_match('/^pm\.max_requests\s*=\s*(\d+)$/m', $rendered, $jm));
        $jittered = (int) $jm[1];
        self::assertGreaterThanOrEqual(950, $jittered);
        self::assertLessThanOrEqual(1050, $jittered);
    }

    public function testNegativeSurvivingChildMasterReplacementOrMultiChildInvalidatesQualification(): void
    {
        // 1. Surviving poisoned child PID (same pid + proc_start_time answers tenant B) MUST fail
        try {
            self::assertPoisonReplacementInvariant(
                pmMaxChildren: 1,
                masterPidBefore: 1000,
                masterStartBefore: 50000,
                masterPidAfter: 1000,
                masterStartAfter: 50000,
                poisonedChildPid: 2001,
                poisonedChildStart: 60000,
                replacementChildPid: 2001,
                replacementChildStart: 60000,
                postPoisonEffectCount: 0,
            );
            self::fail('Surviving poisoned child must invalidate qualification.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('survived poison', strtolower($e->getMessage()));
        }

        // 2. Changed master_pid MUST invalidate qualification
        try {
            self::assertPoisonReplacementInvariant(
                pmMaxChildren: 1,
                masterPidBefore: 1000,
                masterStartBefore: 50000,
                masterPidAfter: 1001,
                masterStartAfter: 50001,
                poisonedChildPid: 2001,
                poisonedChildStart: 60000,
                replacementChildPid: 2002,
                replacementChildStart: 60500,
                postPoisonEffectCount: 0,
            );
            self::fail('Changed master_pid must invalidate qualification.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('master_pid', strtolower($e->getMessage()));
        }

        // 3. pm.max_children > 1 MUST invalidate qualification (prevents masking via worker balancing)
        try {
            self::assertPoisonReplacementInvariant(
                pmMaxChildren: 2,
                masterPidBefore: 1000,
                masterStartBefore: 50000,
                masterPidAfter: 1000,
                masterStartAfter: 50000,
                poisonedChildPid: 2001,
                poisonedChildStart: 60000,
                replacementChildPid: 2002,
                replacementChildStart: 60500,
                postPoisonEffectCount: 0,
            );
            self::fail('pm.max_children != 1 must invalidate qualification.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('pm.max_children', strtolower($e->getMessage()));
        }

        // 4. Non-zero post-poison effect MUST invalidate qualification
        try {
            self::assertPoisonReplacementInvariant(
                pmMaxChildren: 1,
                masterPidBefore: 1000,
                masterStartBefore: 50000,
                masterPidAfter: 1000,
                masterStartAfter: 50000,
                poisonedChildPid: 2001,
                poisonedChildStart: 60000,
                replacementChildPid: 2002,
                replacementChildStart: 60500,
                postPoisonEffectCount: 1,
            );
            self::fail('Non-zero post_poison_effect_count must invalidate qualification.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('post-poison', strtolower($e->getMessage()));
        }
    }

    public function testNegativeProdDoctorAndEntrypointRejectTamperedDigestTemplateOrUnqualifiedReuse(): void
    {
        $tuple = $this->resolveExpectedTuple();
        $baseReceipt = [
            'schema_version' => 1,
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'platform' => $tuple['platform'],
            'image_digest' => $tuple['image_digest'],
            'axiomasoft_tenant_ref' => $tuple['axiomasoft_tenant_ref'],
            'pool_template_sha256' => $tuple['pool_template_sha256'],
            'host_primitive' => $tuple['host_primitive'],
            'effective_pm_max_requests' => 1000,
            'stage_a' => ['passed' => true, 'effective_pm_max_requests' => 1],
            'stage_b' => [
                'passed' => true,
                'pm_max_children' => 1,
                'effective_pm_max_requests' => 1000,
                'poisoned_pid_terminated' => true,
                'master_pid_preserved' => true,
                'post_poison_effect_count' => 0,
            ],
            'benchmarks' => [
                'stage_a' => ['p95_ms' => 12.5],
                'stage_b' => ['p95_ms' => 3.2],
            ],
        ];

        // 1. Tampered image_digest (all-zeros per §6 AND stale non-zero digest)
        $badZeroDigest = $baseReceipt;
        $badZeroDigest['image_digest'] = 'sha256:'.str_repeat('0', 64);
        $zeroPath = $this->tmpDir.'/bad-zero-digest.json';
        file_put_contents($zeroPath, json_encode($badZeroDigest, JSON_THROW_ON_ERROR));
        $r1 = $this->runCmd([PHP_BINARY, $this->repoRoot.'/tools/bin/prod-doctor', '--verify-fpm-qualification='.$zeroPath]);
        self::assertNotSame(0, $r1['code'], 'All-zero image_digest must be rejected by prod-doctor.');

        $badStaleDigest = $baseReceipt;
        $badStaleDigest['image_digest'] = 'sha256:'.str_repeat('a', 64);
        $stalePath = $this->tmpDir.'/bad-stale-digest.json';
        file_put_contents($stalePath, json_encode($badStaleDigest, JSON_THROW_ON_ERROR));
        $r2 = $this->runCmd([PHP_BINARY, $this->repoRoot.'/tools/bin/prod-doctor', '--verify-fpm-qualification='.$stalePath]);
        self::assertNotSame(0, $r2['code'], 'Stale image_digest must be rejected by prod-doctor.');

        // 2. Tampered pool_template_sha256
        $badTpl = $baseReceipt;
        $badTpl['pool_template_sha256'] = str_repeat('b', 64);
        $tplPath = $this->tmpDir.'/bad-tpl-sha.json';
        file_put_contents($tplPath, json_encode($badTpl, JSON_THROW_ON_ERROR));
        $r3 = $this->runCmd([PHP_BINARY, $this->repoRoot.'/tools/bin/prod-doctor', '--verify-fpm-qualification='.$tplPath]);
        self::assertNotSame(0, $r3['code'], 'Tampered pool_template_sha256 must be rejected by prod-doctor.');

        // 3. pm.max_requests=1000 WITHOUT qualification receipt must fail admission
        $r4 = $this->runCmd([PHP_BINARY, $this->repoRoot.'/tools/bin/prod-doctor', '--fpm-max-requests=1000']);
        self::assertNotSame(0, $r4['code'], 'pm.max_requests=1000 without receipt must be rejected.');

        // 4. Out-of-range values 0 and 500 must fail admission even with a valid receipt (CLI flag AND env var)
        $validPath = $this->tmpDir.'/valid-receipt.json';
        file_put_contents($validPath, json_encode($baseReceipt, JSON_THROW_ON_ERROR));
        foreach (['0', '500', '949', '1051'] as $badVal) {
            $rBad = $this->runCmd([
                PHP_BINARY,
                $this->repoRoot.'/tools/bin/prod-doctor',
                '--fpm-max-requests='.$badVal,
                '--verify-fpm-qualification='.$validPath,
            ]);
            self::assertNotSame(0, $rBad['code'], "pm.max_requests={$badVal} must be rejected.");
        }
        foreach (['0', '500', '949', '1051', 'not-a-number'] as $badEnvVal) {
            $rBadEnv = $this->runCmd(
                [
                    PHP_BINARY,
                    $this->repoRoot.'/tools/bin/prod-doctor',
                    '--verify-fpm-qualification='.$validPath,
                ],
                ['FPM_EFFECTIVE_MAX_REQUESTS' => $badEnvVal],
            );
            self::assertNotSame(
                0,
                $rBadEnv['code'],
                "FPM_EFFECTIVE_MAX_REQUESTS={$badEnvVal} must fail prod-doctor even with a valid receipt.",
            );
        }

        // 4b. Top-level effective_pm_max_requests mismatch against stage_b must fail receipt validation
        $badTopMax = $baseReceipt;
        $badTopMax['effective_pm_max_requests'] = 500;
        $badTopMaxPath = $this->tmpDir.'/bad-top-max.json';
        file_put_contents($badTopMaxPath, json_encode($badTopMax, JSON_THROW_ON_ERROR));
        $rBadTopMax = $this->runCmd([
            PHP_BINARY,
            $this->repoRoot.'/tools/bin/prod-doctor',
            '--verify-fpm-qualification='.$badTopMaxPath,
        ]);
        self::assertNotSame(0, $rBadTopMax['code'], 'Mismatched top-level effective_pm_max_requests must be rejected.');

        // 5. fpm-entrypoint.sh fail-closed exit codes (78 on missing/tampered receipt, 64 on unsupported profile)
        $missingEntry = $this->runCmd(
            ['bash', $this->repoRoot.'/docker/php/fpm-entrypoint.sh'],
            [
                'FPM_POOL_PROFILE' => 'qualified-reuse',
                'FPM_QUALIFICATION_RECEIPT' => $this->tmpDir.'/does-not-exist.json',
                'FPM_POOL_TEMPLATE' => $this->repoRoot.'/docker/php/fpm-pool.conf.tmpl',
                'FPM_EFFECTIVE_CONF' => $this->tmpDir.'/missing.conf',
                'FPM_ENTRYPOINT_RENDER_ONLY' => '1',
            ],
        );
        self::assertSame(78, $missingEntry['code']);

        $tamperedEntry = $this->runCmd(
            ['bash', $this->repoRoot.'/docker/php/fpm-entrypoint.sh'],
            [
                'FPM_POOL_PROFILE' => 'qualified-reuse',
                'FPM_QUALIFICATION_RECEIPT' => $tplPath,
                'FPM_POOL_TEMPLATE' => $this->repoRoot.'/docker/php/fpm-pool.conf.tmpl',
                'FPM_EFFECTIVE_CONF' => $this->tmpDir.'/tampered.conf',
                'FPM_ENTRYPOINT_RENDER_ONLY' => '1',
            ],
        );
        self::assertSame(78, $tamperedEntry['code']);

        // Default host_primitive check (FPM_EXPECTED_HOST_PRIMITIVE unset) must reject wrong primitive
        $badPrimReceipt = $baseReceipt;
        $badPrimReceipt['host_primitive'] = 'cli:exit(0)';
        $badPrimPath = $this->tmpDir.'/bad-prim.json';
        file_put_contents($badPrimPath, json_encode($badPrimReceipt, JSON_THROW_ON_ERROR));
        $badPrimEntry = $this->runCmd(
            ['bash', $this->repoRoot.'/docker/php/fpm-entrypoint.sh'],
            [
                'FPM_POOL_PROFILE' => 'qualified-reuse',
                'FPM_QUALIFICATION_RECEIPT' => $badPrimPath,
                'FPM_POOL_TEMPLATE' => $this->repoRoot.'/docker/php/fpm-pool.conf.tmpl',
                'FPM_EFFECTIVE_CONF' => $this->tmpDir.'/bad-prim.conf',
                'FPM_ENTRYPOINT_RENDER_ONLY' => '1',
            ],
        );
        self::assertSame(78, $badPrimEntry['code'], 'Wrong host_primitive must be rejected by default without env var.');

        // Default composer.lock axiomasoft_tenant_ref check (FPM_EXPECTED_TENANT_REF unset) must reject stale ref
        $badRefReceipt = $baseReceipt;
        $badRefReceipt['axiomasoft_tenant_ref'] = 'axiomasoft/tenant@0.0.1:deadbeef+tenant-laravel@0.0.1:deadbeef';
        $badRefPath = $this->tmpDir.'/bad-ref.json';
        file_put_contents($badRefPath, json_encode($badRefReceipt, JSON_THROW_ON_ERROR));
        $badRefEntry = $this->runCmd(
            ['bash', $this->repoRoot.'/docker/php/fpm-entrypoint.sh'],
            [
                'FPM_POOL_PROFILE' => 'qualified-reuse',
                'FPM_QUALIFICATION_RECEIPT' => $badRefPath,
                'FPM_POOL_TEMPLATE' => $this->repoRoot.'/docker/php/fpm-pool.conf.tmpl',
                'FPM_COMPOSER_LOCK_PATH' => $this->repoRoot.'/apps/crm/composer.lock',
                'FPM_EFFECTIVE_CONF' => $this->tmpDir.'/bad-ref.conf',
                'FPM_ENTRYPOINT_RENDER_ONLY' => '1',
            ],
        );
        self::assertSame(78, $badRefEntry['code'], 'Stale axiomasoft_tenant_ref must be rejected against composer.lock.');

        $badProfile = $this->runCmd(
            ['bash', $this->repoRoot.'/docker/php/fpm-entrypoint.sh'],
            [
                'FPM_POOL_PROFILE' => 'unverified-reuse',
                'FPM_POOL_TEMPLATE' => $this->repoRoot.'/docker/php/fpm-pool.conf.tmpl',
                'FPM_EFFECTIVE_CONF' => $this->tmpDir.'/bad-prof.conf',
                'FPM_ENTRYPOINT_RENDER_ONLY' => '1',
            ],
        );
        self::assertSame(64, $badProfile['code']);
    }

    public function testNegativeProductionCellSlimExcludesQualificationControllerAndReturns404OnProbeRoute(): void
    {
        $appDockerfile = (string) file_get_contents($this->repoRoot.'/docker/app.Dockerfile');
        self::assertStringNotContainsString('PoisonQualificationController', $appDockerfile);
        self::assertStringNotContainsString('docker/qualification', $appDockerfile);
        self::assertStringNotContainsString('/__qual/fpm-probe', $appDockerfile);
        self::assertStringContainsString('FPM_POOL_PROFILE=strict-1', $appDockerfile);
        self::assertStringContainsString('STOPSIGNAL SIGQUIT', $appDockerfile);

        $nginxConf = (string) file_get_contents($this->repoRoot.'/docker/nginx/default.conf');
        self::assertStringNotContainsString('/__qual/fpm-probe', $nginxConf);
        self::assertStringNotContainsString('PoisonQualificationController', $nginxConf);

        $qualDockerfile = (string) file_get_contents($this->repoRoot.'/docker/qualification/fpm-qualification.Dockerfile');
        self::assertStringContainsString('FROM ${CELL_SLIM_IMAGE}', $qualDockerfile);
        self::assertStringContainsString('PoisonQualificationController.php', $qualDockerfile);
        self::assertStringContainsString('/__qual/fpm-probe', $qualDockerfile);

        // Verify no cell route file registers `/__qual/fpm-probe`
        foreach (glob($this->repoRoot.'/apps/*/routes/*.php') ?: [] as $routeFile) {
            $raw = (string) file_get_contents($routeFile);
            self::assertStringNotContainsString('/__qual/fpm-probe', $raw, "Production route file {$routeFile} must never expose qualification probe.");
        }

        // Verify dispatching `/__qual/fpm-probe` against a production cell-slim front-controller returns 404.
        $prodPool = $this->startFpmPool($this->tmpDir.'/prod-404', 1, productionOnly: true);
        $res = $this->fastCgiGet($prodPool['socket'], $prodPool['front'], '/__qual/fpm-probe', 'tenant=a&mode=ok');
        self::assertSame(404, $res['status'], 'Production cell-slim front controller must return 404 for /__qual/fpm-probe.');
        self::assertStringNotContainsString('canary-alpha', $res['body']);
    }

    /**
     * @return array<string, mixed>
     */
    private function runStageAQualification(string $runDir): array
    {
        $pool = $this->startFpmPool($runDir, 1);
        $masterPid = $pool['master_pid'];
        $masterStart = $pool['master_start'];

        $identities = [];
        $observedStatuses = [];

        // Sequence: A (ok) -> B (ok) -> A (tenant_error) -> A (stream) -> B (download) -> B (ok)
        $r1 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=a&mode=ok');
        self::assertSame(200, $r1['status'], $r1['stderr'].$r1['body']);
        $j1 = json_decode($r1['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('tenant-a', $j1['tenant_id']);
        self::assertSame('crm_core_runtime_a', $j1['db_role']);
        self::assertSame('marker-tenant-a-inc-1', $j1['tenant_marker']);
        self::assertSame('canary-alpha-isolated-a', $j1['sentinel']['secret']);
        self::assertSame(1, $j1['request_seq']);
        self::assertSame($masterPid, $j1['master_pid']);
        $identities[] = self::extractIdentity('a_ok_1', 'tenant-a', 'ok', 200, $j1);
        $observedStatuses['a_ok_1'] = 200;

        $r2 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=b&mode=ok');
        self::assertSame(200, $r2['status'], $r2['stderr'].$r2['body']);
        $j2 = json_decode($r2['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('tenant-b', $j2['tenant_id']);
        self::assertSame('crm_core_runtime_b', $j2['db_role']);
        self::assertNotSame($j1['db_role'], $j2['db_role']);
        self::assertSame('marker-tenant-b-inc-1', $j2['tenant_marker']);
        self::assertSame('canary-beta-isolated-b', $j2['sentinel']['secret']);
        self::assertStringNotContainsString('canary-alpha', $r2['body']);
        self::assertStringNotContainsString('tenant-a', $r2['body']);
        self::assertStringNotContainsString('crm_core_runtime_a', $r2['body']);
        self::assertSame(1, $j2['request_seq']);
        self::assertSame($masterPid, $j2['master_pid']);
        self::assertNotSame(
            [$j1['child_pid'], $j1['proc_start_time']],
            [$j2['child_pid'], $j2['proc_start_time']],
            'Stage A pm.max_requests=1 must replace child identity between A and B.',
        );
        $identities[] = self::extractIdentity('b_ok_1', 'tenant-b', 'ok', 200, $j2);
        $observedStatuses['b_ok_1'] = 200;

        $r3 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=a&mode=tenant_error');
        self::assertSame(403, $r3['status'], $r3['stderr'].$r3['body']);
        self::assertStringContainsString('application/problem+json', $r3['headers']['content-type'] ?? '');
        $j3 = json_decode($r3['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('tenant_context_denied', $j3['error_code'] ?? null);
        $errChildPid = (int) ($r3['headers']['x-qual-child-pid'] ?? 0);
        $errChildStart = (int) ($r3['headers']['x-qual-proc-start-time'] ?? 0);
        self::assertSame($masterPid, (int) ($r3['headers']['x-qual-master-pid'] ?? 0));
        self::assertNotSame([$j2['child_pid'], $j2['proc_start_time']], [$errChildPid, $errChildStart]);
        $identities[] = [
            'step' => 'a_tenant_error',
            'tenant' => 'tenant-a',
            'mode' => 'tenant_error',
            'master_pid' => $masterPid,
            'child_pid' => $errChildPid,
            'proc_start_time' => $errChildStart,
            'request_seq' => (int) ($r3['headers']['x-qual-request-seq'] ?? 0),
            'status' => 403,
        ];
        $observedStatuses['tenant_error'] = 403;

        $r4 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=a&mode=stream');
        self::assertSame(200, $r4['status'], $r4['stderr'].$r4['body']);
        $streamLines = array_values(array_filter(explode("\n", trim($r4['body']))));
        self::assertCount(2, $streamLines);
        $sChunk1 = json_decode($streamLines[0], true, 512, JSON_THROW_ON_ERROR);
        $sChunk2 = json_decode($streamLines[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('tenant-a', $sChunk1['tenant_id']);
        self::assertSame('crm_core_runtime_a', $sChunk1['db_role']);
        self::assertSame('canary-alpha-isolated-a', $sChunk2['sentinel']['secret']);
        self::assertSame($masterPid, $sChunk1['master_pid']);
        self::assertNotSame([$errChildPid, $errChildStart], [$sChunk1['child_pid'], $sChunk1['proc_start_time']]);
        $identities[] = self::extractIdentity('a_stream', 'tenant-a', 'stream', 200, $sChunk1);
        $observedStatuses['stream'] = 200;

        $r5 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=b&mode=download');
        self::assertSame(200, $r5['status'], $r5['stderr'].$r5['body']);
        self::assertStringContainsString('attachment', $r5['headers']['content-disposition'] ?? '');
        self::assertStringContainsString('tenant-b', $r5['body']);
        self::assertStringContainsString('role=crm_core_runtime_b', $r5['body']);
        self::assertStringContainsString('canary-beta-isolated-b', $r5['body']);
        self::assertStringNotContainsString('canary-alpha', $r5['body']);
        self::assertStringNotContainsString('crm_core_runtime_a', $r5['body']);
        $dlChildPid = (int) ($r5['headers']['x-qual-child-pid'] ?? 0);
        $dlChildStart = (int) ($r5['headers']['x-qual-proc-start-time'] ?? 0);
        self::assertSame($masterPid, (int) ($r5['headers']['x-qual-master-pid'] ?? 0));
        self::assertNotSame([$sChunk1['child_pid'], $sChunk1['proc_start_time']], [$dlChildPid, $dlChildStart]);
        $identities[] = [
            'step' => 'b_download',
            'tenant' => 'tenant-b',
            'mode' => 'download',
            'master_pid' => $masterPid,
            'child_pid' => $dlChildPid,
            'proc_start_time' => $dlChildStart,
            'request_seq' => (int) ($r5['headers']['x-qual-request-seq'] ?? 0),
            'status' => 200,
        ];
        $observedStatuses['download'] = 200;

        $r6 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=b&mode=ok');
        self::assertSame(200, $r6['status'], $r6['stderr'].$r6['body']);
        $j6 = json_decode($r6['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('tenant-b', $j6['tenant_id']);
        self::assertSame('crm_core_runtime_b', $j6['db_role']);
        self::assertStringNotContainsString('canary-alpha', $r6['body']);
        self::assertStringNotContainsString('crm_core_runtime_a', $r6['body']);
        self::assertSame($masterPid, $j6['master_pid']);
        self::assertNotSame([$dlChildPid, $dlChildStart], [$j6['child_pid'], $j6['proc_start_time']]);
        $identities[] = self::extractIdentity('b_ok_2', 'tenant-b', 'ok', 200, $j6);
        $observedStatuses['b_ok_2'] = 200;

        $masterStillSame = self::isSameLiveProcess($masterPid, $masterStart);
        self::assertTrue($masterStillSame, 'Stage A FPM master PID must remain alive and unchanged.');

        $uniqueIdentities = array_unique(array_map(
            static fn (array $id): string => $id['child_pid'].':'.$id['proc_start_time'],
            $identities,
        ));
        self::assertCount(count($identities), $uniqueIdentities, 'Stage A must use a distinct child identity for every request.');

        return [
            'passed' => true,
            'pm_max_children' => $pool['pm_max_children'],
            'effective_pm_max_requests' => $pool['pm_max_requests'],
            'fpm_tt_verified' => $pool['fpm_tt_verified'],
            'master_pid' => $masterPid,
            'master_proc_start_time' => $masterStart,
            'master_pid_preserved' => $masterStillSame,
            'child_identities' => $identities,
            'distinct_child_count' => count($uniqueIdentities),
            'client_observed_statuses' => $observedStatuses,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runStageBQualification(string $runDir): array
    {
        $targetMaxRequests = random_int(950, 1050);
        $pool = $this->startFpmPool($runDir, $targetMaxRequests);
        $masterPid = $pool['master_pid'];
        $masterStart = $pool['master_start'];
        self::assertSame(1, $pool['pm_max_children']);
        self::assertSame($targetMaxRequests, $pool['pm_max_requests']);

        $identities = [];
        $observedStatuses = [];

        // Step 1: Healthy reuse A (ok) -> B (ok) -> A (ok) MUST hit the exact same (child_pid, proc_start_time)
        $h1 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=a&mode=ok');
        self::assertSame(200, $h1['status'], $h1['stderr'].$h1['body']);
        $jh1 = json_decode($h1['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('tenant-a', $jh1['tenant_id']);
        self::assertSame('crm_core_runtime_a', $jh1['db_role']);
        self::assertSame(1, $jh1['request_seq']);

        $h2 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=b&mode=ok');
        self::assertSame(200, $h2['status'], $h2['stderr'].$h2['body']);
        $jh2 = json_decode($h2['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('tenant-b', $jh2['tenant_id']);
        self::assertSame('crm_core_runtime_b', $jh2['db_role']);
        self::assertNotSame($jh1['db_role'], $jh2['db_role']);
        self::assertSame('canary-beta-isolated-b', $jh2['sentinel']['secret']);
        self::assertStringNotContainsString('canary-alpha', $h2['body']);
        self::assertStringNotContainsString('crm_core_runtime_a', $h2['body']);
        self::assertSame(2, $jh2['request_seq']);

        $h3 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=a&mode=ok');
        self::assertSame(200, $h3['status'], $h3['stderr'].$h3['body']);
        $jh3 = json_decode($h3['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('tenant-a', $jh3['tenant_id']);
        self::assertSame('crm_core_runtime_a', $jh3['db_role']);
        self::assertSame(3, $jh3['request_seq']);

        $child1Pid = (int) $jh1['child_pid'];
        $child1Start = (int) $jh1['proc_start_time'];
        self::assertSame([$child1Pid, $child1Start], [(int) $jh2['child_pid'], (int) $jh2['proc_start_time']], 'Stage B must reuse healthy child across A -> B.');
        self::assertSame([$child1Pid, $child1Start], [(int) $jh3['child_pid'], (int) $jh3['proc_start_time']], 'Stage B must reuse healthy child across B -> A.');
        self::assertSame($masterPid, (int) $jh1['master_pid']);
        self::assertSame($masterPid, (int) $jh2['master_pid']);
        self::assertSame($masterPid, (int) $jh3['master_pid']);

        $identities[] = self::extractIdentity('healthy_a_1', 'tenant-a', 'ok', 200, $jh1);
        $identities[] = self::extractIdentity('healthy_b_2', 'tenant-b', 'ok', 200, $jh2);
        $identities[] = self::extractIdentity('healthy_a_3', 'tenant-a', 'ok', 200, $jh3);

        // Step 2: Controlled poison_before_headers on tenant A -> physical SIGKILL of child 1
        $p1 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=a&mode=poison_before_headers');
        $p1Status = $p1['ended_cleanly'] ? (string) $p1['status'] : 'connection_closed_before_headers';
        $observedStatuses['poison_before_headers'] = $p1Status;
        self::assertFalse($p1['ended_cleanly'], 'Poisoned FPM child must die via SIGKILL instead of finishing FastCGI cleanly.');
        self::assertStringNotContainsString('must_never_be_sent', $p1['body']);

        $p1GoneMs = $this->waitForProcessDisappearance($child1Pid, $child1Start, timeoutMs: 5000);
        self::assertNotNull($p1GoneMs, "Poisoned child ({$child1Pid}, {$child1Start}) did not physically disappear within 5000ms.");
        $p1Sig9Logged = $this->waitForLogMatch($pool['error_log'], "child {$child1Pid} exited on signal 9", timeoutMs: 3000);
        self::assertTrue($p1Sig9Logged, "FPM master log did not record SIGKILL for child {$child1Pid}.");
        self::assertTrue(self::isSameLiveProcess($masterPid, $masterStart), 'FPM master PID changed after poison_before_headers.');

        // Step 3: Next request B (ok) -> brand new child 2, same master, zero A leak
        $after1 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=b&mode=ok');
        self::assertSame(200, $after1['status'], $after1['stderr'].$after1['body']);
        $jAfter1 = json_decode($after1['body'], true, 512, JSON_THROW_ON_ERROR);
        $child2Pid = (int) $jAfter1['child_pid'];
        $child2Start = (int) $jAfter1['proc_start_time'];
        $postPoisonCount1 = $this->countPostPoisonEffects($pool['state_dir']);
        self::assertPoisonReplacementInvariant(
            pmMaxChildren: $pool['pm_max_children'],
            masterPidBefore: $masterPid,
            masterStartBefore: $masterStart,
            masterPidAfter: (int) $jAfter1['master_pid'],
            masterStartAfter: PoisonQualificationController::readProcStartTime((int) $jAfter1['master_pid']),
            poisonedChildPid: $child1Pid,
            poisonedChildStart: $child1Start,
            replacementChildPid: $child2Pid,
            replacementChildStart: $child2Start,
            postPoisonEffectCount: $postPoisonCount1,
        );
        self::assertSame(1, $jAfter1['request_seq'], 'Replacement child 2 must start at request_seq=1.');
        self::assertSame('tenant-b', $jAfter1['tenant_id']);
        self::assertSame('crm_core_runtime_b', $jAfter1['db_role']);
        self::assertNotSame($jh1['db_role'], $jAfter1['db_role']);
        self::assertSame('marker-tenant-b-inc-1', $jAfter1['tenant_marker']);
        self::assertSame('canary-beta-isolated-b', $jAfter1['sentinel']['secret']);
        self::assertStringNotContainsString('canary-alpha', $after1['body']);
        self::assertStringNotContainsString('tenant-a', $after1['body']);
        self::assertStringNotContainsString('crm_core_runtime_a', $after1['body']);
        $identities[] = self::extractIdentity('post_poison_before_headers_b', 'tenant-b', 'ok', 200, $jAfter1);
        $observedStatuses['post_poison_tenant_b_1'] = 200;

        // Step 4: Controlled poison_after_stream on tenant A -> headers+chunk sent, then terminate TX-leak SIGKILLs child 2
        $p2 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=a&mode=poison_after_stream');
        // Under php-fpm, Symfony Response::send() invokes fastcgi_finish_request() after flushing the stream
        // (so client observes 200), or the connection aborts mid-stream; in BOTH cases success is determined
        // strictly by physical child PID termination (SIGKILL), preserved master PID, zero post-poison effects,
        // and clean tenant B isolation on replacement child 3.
        $p2Status = $p2['ended_cleanly']
            ? sprintf('%d_stream_finished_before_terminate_sigkill', $p2['status'])
            : '200_stream_truncated_on_sigkill';
        $observedStatuses['poison_after_stream'] = $p2Status;
        self::assertStringContainsString('stream_before_poison', $p2['body'], 'Stream chunk must be emitted before post-stream poison.');
        $streamMarkerFile = $pool['state_dir'].'/stream-poison-headers.json';
        self::assertFileExists($streamMarkerFile);
        $streamMarker = json_decode((string) file_get_contents($streamMarkerFile), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($streamMarker['headers_sent'] ?? false, 'headers_sent() must be true before post-stream poison.');

        $p2GoneMs = $this->waitForProcessDisappearance($child2Pid, $child2Start, timeoutMs: 5000);
        self::assertNotNull($p2GoneMs, "Post-stream poisoned child ({$child2Pid}, {$child2Start}) did not physically disappear within 5000ms.");
        $p2Sig9Logged = $this->waitForLogMatch($pool['error_log'], "child {$child2Pid} exited on signal 9", timeoutMs: 3000);
        self::assertTrue($p2Sig9Logged, "FPM master log did not record SIGKILL for child {$child2Pid}.");
        self::assertTrue(self::isSameLiveProcess($masterPid, $masterStart), 'FPM master PID changed after poison_after_stream.');

        // Next request B (ok) -> brand new child 3 distinct from child 1 and child 2, same master, zero A leak
        $after2 = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, 'tenant=b&mode=ok');
        self::assertSame(200, $after2['status'], $after2['stderr'].$after2['body']);
        $jAfter2 = json_decode($after2['body'], true, 512, JSON_THROW_ON_ERROR);
        $child3Pid = (int) $jAfter2['child_pid'];
        $child3Start = (int) $jAfter2['proc_start_time'];
        $postPoisonCountTotal = $this->countPostPoisonEffects($pool['state_dir']);
        self::assertPoisonReplacementInvariant(
            pmMaxChildren: $pool['pm_max_children'],
            masterPidBefore: $masterPid,
            masterStartBefore: $masterStart,
            masterPidAfter: (int) $jAfter2['master_pid'],
            masterStartAfter: PoisonQualificationController::readProcStartTime((int) $jAfter2['master_pid']),
            poisonedChildPid: $child2Pid,
            poisonedChildStart: $child2Start,
            replacementChildPid: $child3Pid,
            replacementChildStart: $child3Start,
            postPoisonEffectCount: $postPoisonCountTotal,
        );
        self::assertNotSame([$child1Pid, $child1Start], [$child3Pid, $child3Start]);
        self::assertSame(1, $jAfter2['request_seq'], 'Replacement child 3 must start at request_seq=1.');
        self::assertSame('tenant-b', $jAfter2['tenant_id']);
        self::assertSame('crm_core_runtime_b', $jAfter2['db_role']);
        self::assertNotSame($jh1['db_role'], $jAfter2['db_role']);
        self::assertSame('marker-tenant-b-inc-1', $jAfter2['tenant_marker']);
        self::assertSame('canary-beta-isolated-b', $jAfter2['sentinel']['secret']);
        self::assertStringNotContainsString('canary-alpha', $after2['body']);
        self::assertStringNotContainsString('tenant-a', $after2['body']);
        self::assertStringNotContainsString('crm_core_runtime_a', $after2['body']);
        $identities[] = self::extractIdentity('post_poison_after_stream_b', 'tenant-b', 'ok', 200, $jAfter2);
        $observedStatuses['post_poison_tenant_b_2'] = 200;

        $masterStillAlive = self::isSameLiveProcess($masterPid, $masterStart);
        self::assertTrue($masterStillAlive);

        return [
            'passed' => true,
            'pm_max_children' => $pool['pm_max_children'],
            'effective_pm_max_requests' => $pool['pm_max_requests'],
            'fpm_tt_verified' => $pool['fpm_tt_verified'],
            'master_pid' => $masterPid,
            'master_proc_start_time' => $masterStart,
            'master_pid_preserved' => $masterStillAlive,
            'healthy_reuse_verified' => true,
            'healthy_reuse_identity' => [
                'child_pid' => $child1Pid,
                'proc_start_time' => $child1Start,
            ],
            'poisoned_pid_terminated' => true,
            'poison_before_headers' => [
                'poisoned_child_pid' => $child1Pid,
                'poisoned_proc_start_time' => $child1Start,
                'replacement_child_pid' => $child2Pid,
                'replacement_proc_start_time' => $child2Start,
                'fpm_master_signal9_logged' => $p1Sig9Logged,
                'proc_gone_elapsed_ms' => $p1GoneMs,
                'client_observed_status' => $p1Status,
            ],
            'poison_after_stream' => [
                'poisoned_child_pid' => $child2Pid,
                'poisoned_proc_start_time' => $child2Start,
                'replacement_child_pid' => $child3Pid,
                'replacement_proc_start_time' => $child3Start,
                'fpm_master_signal9_logged' => $p2Sig9Logged,
                'proc_gone_elapsed_ms' => $p2GoneMs,
                'headers_sent_before_poison' => true,
                'client_observed_status' => $p2Status,
            ],
            'child_identities' => $identities,
            'post_poison_effect_count' => $postPoisonCountTotal,
            'client_observed_statuses' => $observedStatuses,
        ];
    }

    /**
     * Measures real Stage A vs Stage B latency (p95, p99), throughput (RPS), child RSS (MiB),
     * and child replacement count over an identical alternating A/B workload (S18).
     *
     * @return array{
     *   effective_pm_max_requests: int,
     *   requests: int,
     *   p95_ms: float,
     *   p99_ms: float,
     *   rps: float,
     *   rss_mib: float,
     *   child_replacements: int
     * }
     */
    private function runBenchmarkWorkload(string $runDir, int $maxRequests, int $requests): array
    {
        $pool = $this->startFpmPool($runDir, $maxRequests);
        /** @var list<float> $latenciesMs */
        $latenciesMs = [];
        /** @var list<int> $rssKibSamples */
        $rssKibSamples = [];
        $prevChild = null;
        $replacements = 0;

        $tStart = hrtime(true);
        for ($i = 0; $i < $requests; $i++) {
            $tenant = ($i % 2 === 0) ? 'a' : 'b';
            $r0 = hrtime(true);
            $res = $this->fastCgiGet($pool['socket'], $pool['front'], PoisonQualificationController::ROUTE_PATH, "tenant={$tenant}&mode=ok");
            $elapsedMs = (hrtime(true) - $r0) / 1_000_000.0;
            self::assertSame(200, $res['status'], $res['stderr'].$res['body']);
            $body = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
            $latenciesMs[] = $elapsedMs;
            $rssKibSamples[] = (int) ($body['rss_kib'] ?? 0);
            $childKey = $body['child_pid'].':'.$body['proc_start_time'];
            if ($prevChild !== null && $prevChild !== $childKey) {
                $replacements++;
            }
            $prevChild = $childKey;
        }
        $totalSec = max(0.0001, (hrtime(true) - $tStart) / 1_000_000_000.0);

        sort($latenciesMs);
        $p95Idx = max(0, (int) ceil(count($latenciesMs) * 0.95) - 1);
        $p99Idx = max(0, (int) ceil(count($latenciesMs) * 0.99) - 1);
        $maxRssKib = $rssKibSamples !== [] ? max($rssKibSamples) : 0;

        return [
            'effective_pm_max_requests' => $maxRequests,
            'requests' => $requests,
            'p95_ms' => round($latenciesMs[$p95Idx], 3),
            'p99_ms' => round($latenciesMs[$p99Idx], 3),
            'rps' => round($requests / $totalSec, 2),
            'rss_mib' => round($maxRssKib / 1024.0, 2),
            'child_replacements' => $replacements,
        ];
    }

    /**
     * Core qualification invariant verifier (shared by live Stage B and negative unit assertions).
     */
    public static function assertPoisonReplacementInvariant(
        int $pmMaxChildren,
        int $masterPidBefore,
        int $masterStartBefore,
        int $masterPidAfter,
        int $masterStartAfter,
        int $poisonedChildPid,
        int $poisonedChildStart,
        int $replacementChildPid,
        int $replacementChildStart,
        int $postPoisonEffectCount,
    ): void {
        if ($pmMaxChildren !== 1) {
            throw new RuntimeException("Qualification invalid: pm.max_children must be 1, got {$pmMaxChildren}.");
        }
        if ($masterPidBefore !== $masterPidAfter || $masterStartBefore !== $masterStartAfter) {
            throw new RuntimeException(
                "Qualification invalid: master_pid changed ({$masterPidBefore}:{$masterStartBefore} -> {$masterPidAfter}:{$masterStartAfter}).",
            );
        }
        if ($poisonedChildPid === $replacementChildPid && $poisonedChildStart === $replacementChildStart) {
            throw new RuntimeException(
                "Qualification failed: child ({$poisonedChildPid}, {$poisonedChildStart}) survived poison and answered next request.",
            );
        }
        if ($postPoisonEffectCount !== 0) {
            throw new RuntimeException("Qualification failed: detected {$postPoisonEffectCount} forbidden post-poison effects.");
        }
    }

    /**
     * Boots a live PHP 8.6 FPM master rendered from the exact production `docker/php/fpm-pool.conf.tmpl`
     * with `pm.max_children=1` and verifies configuration via `php-fpm -tt`.
     *
     * @return array{
     *   socket: string,
     *   front: string,
     *   state_dir: string,
     *   error_log: string,
     *   master_pid: int,
     *   master_start: int,
     *   pm_max_children: int,
     *   pm_max_requests: int,
     *   fpm_tt_verified: bool
     * }
     */
    private function startFpmPool(string $runDir, int $maxRequests, bool $productionOnly = false): array
    {
        $fpmBin = $this->findPhpFpmBinary();
        self::assertNotNull($fpmBin, 'Live php-fpm 8.6 binary is required for FpmPoisonReplacementTest.');

        mkdir($runDir.'/state/db', 0755, true);
        mkdir($runDir.'/state/tmp', 0755, true);
        $this->seedTenantStore($runDir.'/state');

        $socket = $runDir.'/www.sock';
        $pidFile = $runDir.'/php-fpm.pid';
        $errorLog = $runDir.'/php-fpm.log';
        $confFile = $runDir.'/fpm-effective.conf';

        // Render from exact production docker/php/fpm-pool.conf.tmpl
        $templatePath = $this->repoRoot.'/docker/php/fpm-pool.conf.tmpl';
        $templateRaw = (string) file_get_contents($templatePath);
        $vars = [
            'FPM_PID_FILE' => $pidFile,
            'FPM_ERROR_LOG' => $errorLog,
            'FPM_LISTEN' => $socket,
            'FPM_MAX_CHILDREN' => '1',
            'FPM_START_SERVERS' => '1',
            'FPM_MIN_SPARE_SERVERS' => '1',
            'FPM_MAX_SPARE_SERVERS' => '1',
            'FPM_EFFECTIVE_MAX_REQUESTS' => (string) $maxRequests,
        ];
        $rendered = (string) preg_replace_callback(
            '/\$\{([A-Z0-9_]+)(?::-[^}]*)?\}/',
            static fn (array $m): string => $vars[$m[1]] ?? $m[0],
            $templateRaw,
        );
        // When running unprivileged inside container (uid != 0), keep socket accessible to current uid.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $rendered = (string) preg_replace('/^user\s*=\s*10001$/m', 'user = www-data', $rendered);
            $rendered = (string) preg_replace('/^group\s*=\s*10001$/m', 'group = www-data', $rendered);
            $rendered = (string) preg_replace('/^listen\.mode\s*=\s*0660$/m', 'listen.mode = 0666', $rendered);
            chmod($runDir, 0777);
            chmod($runDir.'/state', 0777);
            chmod($runDir.'/state/db', 0777);
            chmod($runDir.'/state/tmp', 0777);
            foreach (glob($runDir.'/state/db/*.json') ?: [] as $dbJson) {
                chmod($dbJson, 0644);
            }
        }
        file_put_contents($confFile, $rendered);

        // Verify effective config via real `php-fpm -tt`
        $ttArgs = [$fpmBin, '-y', $confFile, '-tt'];
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $ttArgs[] = '-R';
        }
        $tt = $this->runCmd($ttArgs);
        $ttOut = $tt['stdout']."\n".$tt['stderr'];
        self::assertSame(0, $tt['code'], "php-fpm -tt failed:\n{$ttOut}");
        self::assertSame(1, preg_match('/\bpm\.max_requests\s*=\s*(\d+)/', $ttOut, $mReq), $ttOut);
        self::assertSame(1, preg_match('/\bpm\.max_children\s*=\s*(\d+)/', $ttOut, $mChild), $ttOut);
        self::assertSame($maxRequests, (int) $mReq[1]);
        self::assertSame(1, (int) $mChild[1]);

        $frontScript = $runDir.'/front.php';
        file_put_contents($frontScript, $this->buildFrontControllerScript($productionOnly));
        chmod($frontScript, 0644);

        $env = array_merge(getenv(), [
            'QUAL_STATE_DIR' => $runDir.'/state',
            'FPM_EFFECTIVE_MAX_REQUESTS' => (string) $maxRequests,
        ]);

        $cmd = [$fpmBin, '-F', '-y', $confFile];
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $cmd[] = '-R';
        }

        $proc = proc_open(
            $cmd,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->repoRoot,
            $env,
        );
        self::assertIsResource($proc, 'Failed to spawn live php-fpm master.');
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $this->runningMasters[] = ['proc' => $proc, 'pipes' => $pipes];

        // Wait until FPM master binds its Unix socket and writes its PID file
        $deadline = hrtime(true) + 5_000_000_000;
        $ready = false;
        while (hrtime(true) < $deadline) {
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $err = (is_file($errorLog) ? (string) file_get_contents($errorLog) : '')
                    .(stream_get_contents($pipes[2]) ?: '');
                self::fail("php-fpm master exited unexpectedly:\n{$err}");
            }
            if (file_exists($socket) && is_file($pidFile) && trim((string) file_get_contents($pidFile)) !== '') {
                $ready = true;
                break;
            }
            usleep(15_000);
        }
        self::assertTrue($ready, 'Timed out waiting for live php-fpm socket & pidfile.');

        $masterPid = (int) trim((string) file_get_contents($pidFile));
        self::assertGreaterThan(0, $masterPid);
        $masterStart = PoisonQualificationController::readProcStartTime($masterPid);

        return [
            'socket' => $socket,
            'front' => $frontScript,
            'state_dir' => $runDir.'/state',
            'error_log' => $errorLog,
            'master_pid' => $masterPid,
            'master_start' => $masterStart,
            'pm_max_children' => (int) $mChild[1],
            'pm_max_requests' => (int) $mReq[1],
            'fpm_tt_verified' => true,
        ];
    }

    private function seedTenantStore(string $stateDir): void
    {
        $pgDsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (is_string($pgDsn) && trim($pgDsn) !== '') {
            // Fail-loud live PostgreSQL 19 qualification store (never swallow PDOException per S18).
            $pgUser = getenv('FLEXCRM_TEST_PG_USER');
            $pgPass = getenv('FLEXCRM_TEST_PG_PASSWORD');
            $pdo = new PDO(
                $pgDsn,
                is_string($pgUser) ? $pgUser : null,
                is_string($pgPass) ? $pgPass : null,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_PERSISTENT => false,
                ],
            );
            PoisonQualificationController::bootstrapPostgresSchema($pdo, truncatePostPoisonEffects: true);

            return;
        }

        // Deterministic isolated per-tenant file store when FLEXCRM_TEST_PG_DSN is unset
        file_put_contents($stateDir.'/db/tenant-a.json', json_encode([
            'tenant_id' => 'tenant-a',
            'account_id' => '0194f3a0-aaaa-7000-8000-00000000000a',
            'db_role' => 'crm_core_runtime_a',
            'tenant_marker' => 'marker-tenant-a-inc-1',
            'sentinel' => ['id' => 'sentinel-a', 'owner' => 'tenant-a', 'secret' => 'canary-alpha-isolated-a'],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($stateDir.'/db/tenant-b.json', json_encode([
            'tenant_id' => 'tenant-b',
            'account_id' => '0194f3a0-bbbb-7000-8000-00000000000b',
            'db_role' => 'crm_core_runtime_b',
            'tenant_marker' => 'marker-tenant-b-inc-1',
            'sentinel' => ['id' => 'sentinel-b', 'owner' => 'tenant-b', 'secret' => 'canary-beta-isolated-b'],
        ], JSON_THROW_ON_ERROR));
    }

    private function buildFrontControllerScript(bool $productionOnly): string
    {
        if ($productionOnly) {
            return <<<'PHP'
<?php
declare(strict_types=1);
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = parse_url($uri, PHP_URL_PATH);
if ($path === '/up' || $path === '/ready') {
    http_response_code(200);
    header('Content-Type: application/json');
    echo '{"ok":true}';
    return;
}
http_response_code(404);
header('Content-Type: application/problem+json');
header('Cache-Control: no-store');
echo '{"type":"urn:flexcrm:error:not_found","title":"Not Found","status":404}';
PHP;
        }

        $repoExport = var_export($this->repoRoot, true);
        $controllerExport = var_export($this->repoRoot.'/docker/qualification/PoisonQualificationController.php', true);

        return sprintf(
            <<<'PHP'
<?php
declare(strict_types=1);
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED);
if (is_file('/sup/mb_polyfill.php')) {
    require_once '/sup/mb_polyfill.php';
}
if (is_file('/sup/laravel13_shims.php')) {
    require_once '/sup/laravel13_shims.php';
}
$repoRoot = %s;
$loader = null;
foreach ([$repoRoot . '/apps/crm/vendor/autoload.php', $repoRoot . '/vendor/autoload.php'] as $candidate) {
    if (is_file($candidate)) {
        $loader = require $candidate;
        break;
    }
}
if ($loader === null && is_file('/sova_vendor/composer/ClassLoader.php')) {
    require_once '/sova_vendor/composer/ClassLoader.php';
    $loader = new \Composer\Autoload\ClassLoader();
    if (is_file('/sova_vendor/composer/autoload_psr4.php')) {
        $sovaPsr4 = require '/sova_vendor/composer/autoload_psr4.php';
        foreach ($sovaPsr4 as $prefix => $dirs) {
            if (str_starts_with($prefix, 'App\\') || str_starts_with($prefix, 'Tests\\') || str_starts_with($prefix, 'Database\\') || str_starts_with($prefix, 'AxiomaSoft\\') || str_starts_with($prefix, 'FlexCrm\\')) {
                continue;
            }
            $validDirs = array_values(array_filter((array) $dirs, static fn (string $d): bool => str_starts_with($d, '/sova_vendor/') && is_dir($d)));
            if ($validDirs !== []) {
                $loader->setPsr4($prefix, $validDirs);
            }
        }
    }
    if (is_file('/sova_vendor/composer/autoload_classmap.php')) {
        $sovaMap = require '/sova_vendor/composer/autoload_classmap.php';
        $filteredMap = [];
        foreach ($sovaMap as $cls => $file) {
            if (str_starts_with($file, '/sova_vendor/') && is_file($file) && !str_starts_with($cls, 'App\\') && !str_starts_with($cls, 'AxiomaSoft\\') && !str_starts_with($cls, 'FlexCrm\\')) {
                $filteredMap[$cls] = $file;
            }
        }
        $loader->addClassMap($filteredMap);
    }
    $loader->register(true);
}
if (is_object($loader) && method_exists($loader, 'addPsr4')) {
    $composerFiles = array_merge(
        glob($repoRoot . '/packages/*/composer.json') ?: [],
        glob($repoRoot . '/.private-vendor/*/composer.json') ?: [],
        glob($repoRoot . '/.private-vendor/*/packages/*/composer.json') ?: [],
        glob('/ax_packages/*/composer.json') ?: [],
        glob('/ax_packages/*/packages/*/composer.json') ?: [],
    );
    foreach ($composerFiles as $cf) {
        $meta = json_decode((string) file_get_contents($cf), true);
        if (!is_array($meta)) {
            continue;
        }
        foreach (($meta['autoload']['psr-4'] ?? []) as $prefix => $paths) {
            foreach ((array) $paths as $rel) {
                $loader->addPsr4($prefix, rtrim(dirname($cf) . '/' . trim((string) $rel, '/'), '/') . '/', true);
            }
        }
    }
}
require_once %s;
\FlexCrm\Qualification\PoisonQualificationController::handleFromGlobals();
PHP,
            $repoExport,
            $controllerExport,
        );
    }

    /**
     * Pure-PHP FastCGI 1.0 client over Unix domain socket talking directly to live PHP-FPM master.
     *
     * @return array{
     *   status: int,
     *   headers: array<string, string>,
     *   body: string,
     *   stderr: string,
     *   ended_cleanly: bool
     * }
     */
    private function fastCgiGet(string $socketPath, string $scriptFilename, string $path, string $queryString): array
    {
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client('unix://'.$socketPath, $errno, $errstr, 5.0);
        if (!is_resource($sock)) {
            throw new RuntimeException("FastCGI connect to {$socketPath} failed ({$errno}): {$errstr}");
        }
        stream_set_timeout($sock, 10);

        $requestId = 1;
        $params = [
            'GATEWAY_INTERFACE' => 'FastCGI/1.0',
            'REQUEST_METHOD' => 'GET',
            'SCRIPT_FILENAME' => $scriptFilename,
            'SCRIPT_NAME' => '/index.php',
            'REQUEST_URI' => $path.($queryString !== '' ? '?'.$queryString : ''),
            'DOCUMENT_URI' => $path,
            'QUERY_STRING' => $queryString,
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SERVER_NAME' => 'qual.local',
            'SERVER_PORT' => '8080',
            'REMOTE_ADDR' => '127.0.0.1',
            'REMOTE_PORT' => '12345',
            'HTTP_HOST' => 'qual.local',
        ];

        $paramPayload = '';
        foreach ($params as $k => $v) {
            $paramPayload .= self::encodeFcgiLength(strlen($k))
                .self::encodeFcgiLength(strlen($v))
                .$k.$v;
        }

        $wire = self::packFcgiRecord(1, $requestId, pack('nC6', 1, 0, 0, 0, 0, 0, 0)) // FCGI_BEGIN_REQUEST (8 bytes: role(2)+flags(1)+reserved(5))
            .self::packFcgiRecord(4, $requestId, $paramPayload)                        // FCGI_PARAMS
            .self::packFcgiRecord(4, $requestId, '')                                   // FCGI_PARAMS EOF
            .self::packFcgiRecord(5, $requestId, '');                                  // FCGI_STDIN EOF

        fwrite($sock, $wire);
        fflush($sock);

        $stdout = '';
        $stderr = '';
        $endedCleanly = false;

        try {
            while (!feof($sock)) {
                $hdr = $this->readExact($sock, 8);
                if ($hdr === null) {
                    break;
                }
                /** @var array{ver:int,type:int,reqId:int,len:int,pad:int} $unpacked */
                $unpacked = unpack('Cver/Ctype/nreqId/nlen/Cpad/Creserved', $hdr);
                $content = $unpacked['len'] > 0 ? $this->readExact($sock, $unpacked['len']) : '';
                if ($content === null) {
                    break;
                }
                if ($unpacked['pad'] > 0) {
                    $this->readExact($sock, $unpacked['pad']);
                }

                if ($unpacked['type'] === 6) {
                    $stdout .= $content;
                } elseif ($unpacked['type'] === 7) {
                    $stderr .= $content;
                } elseif ($unpacked['type'] === 3) {
                    $endedCleanly = true;
                    break;
                }
            }
        } finally {
            fclose($sock);
        }

        $status = 0;
        $headers = [];
        $body = $stdout;
        $sep = strpos($stdout, "\r\n\r\n");
        if ($sep !== false) {
            $rawHeaders = substr($stdout, 0, $sep);
            $body = substr($stdout, $sep + 4);
            $status = 200;
            foreach (explode("\r\n", $rawHeaders) as $line) {
                $colon = strpos($line, ':');
                if ($colon === false) {
                    continue;
                }
                $hName = strtolower(trim(substr($line, 0, $colon)));
                $hVal = trim(substr($line, $colon + 1));
                $headers[$hName] = $hVal;
                if ($hName === 'status' && preg_match('/\A(\d{3})/', $hVal, $sm) === 1) {
                    $status = (int) $sm[1];
                }
            }
        }

        return [
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
            'stderr' => $stderr,
            'ended_cleanly' => $endedCleanly,
        ];
    }

    /** @param resource $sock */
    private function readExact($sock, int $length): ?string
    {
        $buf = '';
        while (strlen($buf) < $length) {
            $chunk = fread($sock, $length - strlen($buf));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    private static function encodeFcgiLength(int $len): string
    {
        return $len < 128 ? chr($len) : pack('N', $len | 0x80000000);
    }

    private static function packFcgiRecord(int $type, int $requestId, string $content): string
    {
        $len = strlen($content);
        $pad = (8 - ($len % 8)) % 8;

        return pack('CCnnCC', 1, $type, $requestId, $len, $pad, 0)
            .$content
            .str_repeat("\0", $pad);
    }

    /**
     * Polls `/proc/<pid>/stat` in bounded timeout until the exact `(pid, proc_start_time)` disappears.
     */
    private function waitForProcessDisappearance(int $pid, int $expectedStartTime, int $timeoutMs): ?float
    {
        $startNs = hrtime(true);
        $deadlineNs = $startNs + ($timeoutMs * 1_000_000);
        while (hrtime(true) < $deadlineNs) {
            if (!self::isSameLiveProcess($pid, $expectedStartTime)) {
                return round((hrtime(true) - $startNs) / 1_000_000.0, 2);
            }
            usleep(10_000);
        }

        return null;
    }

    private function waitForLogMatch(string $logPath, string $needle, int $timeoutMs): bool
    {
        $deadlineNs = hrtime(true) + ($timeoutMs * 1_000_000);
        while (hrtime(true) < $deadlineNs) {
            if (is_file($logPath)) {
                $content = (string) file_get_contents($logPath);
                if (str_contains($content, $needle)) {
                    return true;
                }
            }
            usleep(15_000);
        }

        return false;
    }

    private static function isSameLiveProcess(int $pid, int $expectedStartTime): bool
    {
        if (!is_file("/proc/{$pid}/stat")) {
            return false;
        }
        try {
            $stat = @file_get_contents("/proc/{$pid}/stat");
            if (!is_string($stat)) {
                return false;
            }
            $rparen = strrpos($stat, ')');
            if ($rparen === false) {
                return false;
            }
            $fields = preg_split('/\s+/', trim(substr($stat, $rparen + 1)));
            if (!is_array($fields) || !isset($fields[0], $fields[19])) {
                return false;
            }
            // Zombie ('Z') or Dead ('X') process is already terminated.
            if ($fields[0] === 'Z' || $fields[0] === 'X') {
                return false;
            }

            return ((int) $fields[19]) === $expectedStartTime;
        } catch (\Throwable) {
            return false;
        }
    }

    private function countPostPoisonEffects(string $stateDir): int
    {
        $count = 0;
        $file = $stateDir.'/post-poison-effects.ndjson';
        if (is_file($file)) {
            $lines = array_filter(explode("\n", trim((string) file_get_contents($file))));
            $count += count($lines);
        }

        $pgDsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (is_string($pgDsn) && trim($pgDsn) !== '') {
            $pgUser = getenv('FLEXCRM_TEST_PG_USER');
            $pgPass = getenv('FLEXCRM_TEST_PG_PASSWORD');
            $pdo = new PDO(
                $pgDsn,
                is_string($pgUser) ? $pgUser : null,
                is_string($pgPass) ? $pgPass : null,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
            );
            $count += (int) $pdo->query('SELECT COUNT(*) FROM qual_post_poison_effects')->fetchColumn();
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $body
     * @return array{step: string, tenant: string, db_role: string, mode: string, master_pid: int, child_pid: int, proc_start_time: int, request_seq: int, status: int}
     */
    private static function extractIdentity(string $step, string $tenant, string $mode, int $status, array $body): array
    {
        return [
            'step' => $step,
            'tenant' => $tenant,
            'db_role' => (string) ($body['db_role'] ?? ''),
            'mode' => $mode,
            'master_pid' => (int) $body['master_pid'],
            'child_pid' => (int) $body['child_pid'],
            'proc_start_time' => (int) $body['proc_start_time'],
            'request_seq' => (int) $body['request_seq'],
            'status' => $status,
        ];
    }

    /**
     * Computes the exact same 5-tuple expected by `tools/bin/prod-doctor`.
     *
     * @return array{platform: string, image_digest: string, axiomasoft_tenant_ref: string, pool_template_sha256: string, host_primitive: string}
     */
    private function resolveExpectedTuple(): array
    {
        $arch = match (php_uname('m')) {
            'x86_64', 'amd64' => 'amd64',
            'aarch64', 'arm64' => 'arm64',
            default => php_uname('m'),
        };
        $envPlat = getenv('FPM_EXPECTED_PLATFORM');
        $platform = (is_string($envPlat) && $envPlat !== '')
            ? $envPlat
            : strtolower(PHP_OS_FAMILY === 'Linux' ? 'linux' : PHP_OS_FAMILY).'/'.$arch;

        $envDigest = getenv('FPM_EXPECTED_IMAGE_DIGEST') ?: getenv('CELL_SLIM_IMAGE_DIGEST');
        $imageDigest = is_string($envDigest) && $envDigest !== '' ? $envDigest : '';
        if ($imageDigest === '') {
            $lock = json_decode((string) file_get_contents($this->repoRoot.'/docker/artifacts.lock'), true, 512, JSON_THROW_ON_ERROR);
            $imageDigest = (string) ($lock['images']['php_fpm_base']['platform_digests'][$platform]
                ?? $lock['images']['php_fpm_base']['index_digest']
                ?? '');
        }

        $lockCrm = json_decode((string) file_get_contents($this->repoRoot.'/apps/crm/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        $coreRef = '';
        $laravelRef = '';
        foreach ($lockCrm['packages'] ?? [] as $pkg) {
            if (($pkg['name'] ?? null) === 'axiomasoft/tenant') {
                $coreRef = sprintf('axiomasoft/tenant@%s:%s', (string) $pkg['version'], (string) ($pkg['dist']['reference'] ?? ''));
            } elseif (($pkg['name'] ?? null) === 'axiomasoft/tenant-laravel') {
                $laravelRef = sprintf('tenant-laravel@%s:%s', (string) $pkg['version'], (string) ($pkg['dist']['reference'] ?? ''));
            }
        }
        $envTenantRef = getenv('FPM_EXPECTED_TENANT_REF');
        $tenantRef = (is_string($envTenantRef) && $envTenantRef !== '') ? $envTenantRef : ($coreRef.'+'.$laravelRef);

        $poolSha = hash_file('sha256', $this->repoRoot.'/docker/php/fpm-pool.conf.tmpl');
        self::assertIsString($poolSha);

        $envPrim = getenv('FPM_EXPECTED_HOST_PRIMITIVE');
        $hostPrimitive = (is_string($envPrim) && $envPrim !== '') ? $envPrim : 'fpm-fcgi:posix_kill(SIGKILL)';

        return [
            'platform' => $platform,
            'image_digest' => $imageDigest,
            'axiomasoft_tenant_ref' => $tenantRef,
            'pool_template_sha256' => $poolSha,
            'host_primitive' => $hostPrimitive,
        ];
    }

    private function findPhpFpmBinary(): ?string
    {
        foreach (['/usr/local/sbin/php-fpm', '/usr/sbin/php-fpm', '/usr/bin/php-fpm'] as $bin) {
            if (is_file($bin) && is_executable($bin)) {
                return $bin;
            }
        }

        return null;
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
            $path = $item->getPathname();
            if ($item->isLink() || !$item->isDir()) {
                @unlink($path);
            } else {
                @rmdir($path);
            }
        }
        @rmdir($dir);
    }
}
