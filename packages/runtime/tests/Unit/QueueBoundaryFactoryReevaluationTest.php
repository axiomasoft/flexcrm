<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use FlexChassis\Runtime\Tenancy\CellTenantRuntimeFactory;
use FlexChassis\Runtime\Tenancy\QueueBoundaryFactory;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tenant\Data\Context\Selection;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Runtime\SafeTenantRuntime;

final class QueueBoundaryFactoryReevaluationTest extends TestCase
{
    private const string ACCOUNT_A = '0194f3a0-0001-7000-8000-00000000000a';
    private const string ACCOUNT_B = '0194f3a0-0001-7000-8000-00000000000b';
    private const string GEN_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string GEN_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    /** @var array<string, int> */
    private const array BASE_VERSIONS = [
        'binding_version' => 12,
        'placement_epoch' => 4,
        'policy_epoch' => 6,
        'staff_epoch' => 9,
    ];

    private string $directory;
    private string $sqlitePath;
    private ConnectionHygiene $hygiene;
    private QueueRegistry $registry;
    private QueueContextBoundary $boundary;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/queue-c10-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        file_put_contents($this->directory.'/queue-hmac.json', json_encode([
            'active' => 'current',
            'keys' => ['current' => base64_encode(str_repeat('k', 32))],
        ], JSON_THROW_ON_ERROR));
        $this->sqlitePath = $this->directory.'/outcomes.sqlite';
        $this->initSqlite($this->sqlitePath);

        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $this->hygiene = new ConnectionHygiene($db);
        $this->registry = new QueueRegistry(new FileSecrets($this->directory), $this->hygiene);
        $this->boundary = new QueueContextBoundary($this->registry, $this->hygiene);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);
    }

    /** C10-01: Mandatory versions cannot be bypassed at enqueue or receive time. */
    public function testMandatoryVersionsCannotBeBypassed(): void
    {
        // Enqueue rejects incomplete versions.
        try {
            QueueBoundaryFactory::envelopePayload('op-incomplete', self::GEN_A, ['binding_version' => 12]);
            self::fail('envelopePayload must require all mandatory version fields.');
        } catch (LogicException) {
        }

        // Case 1: policy_epoch drift with provider -> 0 effects, 1 reconciliation.
        $this->assertVersionCaseBlocked('drift-with-provider', QueueBoundaryFactory::envelopePayload(
            'op-v-1', self::GEN_A, self::BASE_VERSIONS, ['tenant_ref' => self::ACCOUNT_A],
        ), ['binding_version' => 12, 'placement_epoch' => 4, 'policy_epoch' => 7, 'staff_epoch' => 9], true, 'version_mismatch');

        // Case 2: policy_epoch drift WITHOUT provider -> 0 effects, 1 reconciliation.
        $this->assertVersionCaseBlocked('drift-no-provider', QueueBoundaryFactory::envelopePayload(
            'op-v-2', self::GEN_A, self::BASE_VERSIONS, ['tenant_ref' => self::ACCOUNT_A],
        ), null, false, 'current_versions_provider_missing');

        // Case 3: missing policy_epoch in payload -> 0 effects, 1 reconciliation.
        $this->assertVersionCaseBlocked('missing-policy', [
            'operation_ref' => 'op-v-3',
            'recovery_generation' => self::GEN_A,
            'binding_version' => 12,
            'placement_epoch' => 4,
            'staff_epoch' => 9,
            'tenant_ref' => self::ACCOUNT_A,
        ], self::BASE_VERSIONS, true, 'missing_required_version');

        // Case 4: policy_epoch=null in payload -> 0 effects, 1 reconciliation.
        $this->assertVersionCaseBlocked('null-policy', [
            'operation_ref' => 'op-v-4',
            'recovery_generation' => self::GEN_A,
            'binding_version' => 12,
            'placement_epoch' => 4,
            'policy_epoch' => null,
            'staff_epoch' => 9,
            'tenant_ref' => self::ACCOUNT_A,
        ], self::BASE_VERSIONS, true, 'missing_required_version');

        // Case 5: legacy idempotency_key with no expected versions -> 0 effects, 1 reconciliation.
        $this->assertVersionCaseBlocked('legacy-no-versions', [
            'idempotency_key' => 'legacy-op-5',
            'recovery_generation' => self::GEN_A,
            'tenant_ref' => self::ACCOUNT_A,
        ], self::BASE_VERSIONS, true, 'missing_required_version');

        // Case 6: missing current policy_epoch from provider -> 0 effects, 1 reconciliation.
        $this->assertVersionCaseBlocked('missing-current-policy', QueueBoundaryFactory::envelopePayload(
            'op-v-6', self::GEN_A, self::BASE_VERSIONS, ['tenant_ref' => self::ACCOUNT_A],
        ), ['binding_version' => 12, 'placement_epoch' => 4, 'staff_epoch' => 9], true, 'missing_current_version');
    }

    /** C10-02: Outcome is strictly bound to scope, job type, command fingerprint, and consistent key aliases. */
    public function testOutcomeIdentityIsolationAndConflictingKeyAliases(): void
    {
        $pdo = $this->openSqlite($this->sqlitePath);
        $bindingA = new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_A);
        $bindingB = new CellTenantBinding(self::ACCOUNT_B, 'inc-1', 'pg:B', self::GEN_B);
        $active = $bindingA;
        $runtime = CellTenantRuntimeFactory::buildRuntime(static function () use (&$active): CellTenantBinding {
            return $active;
        });

        $writes = ['A' => 0, 'B' => 0];
        $reconciliations = [];
        $factory = new QueueBoundaryFactory($this->registry, $runtime, static function () use (&$active): string {
            return $active->recoveryGeneration;
        });

        $factory->registerReevaluated(
            'tenant.i4.iso',
            static fn (array $p): Selection => (new CellTenantBinding(
                (string) $p['tenant_ref'], 'inc-1', $p['tenant_ref'] === self::ACCOUNT_A ? 'pg:A' : 'pg:B', (string) $p['recovery_generation'],
            ))->toSelection(),
            static function (array $p) use (&$writes, $pdo): string {
                $t = $p['tenant_ref'] === self::ACCOUNT_A ? 'A' : 'B';
                $writes[$t]++;
                $pdo->prepare('INSERT INTO effects (tenant, op_key, amount) VALUES (?, ?, ?)')->execute([$t, $p['operation_ref'], $p['amount']]);

                return "committed:{$t}:{$p['operation_ref']}:{$p['amount']}";
            },
            fn (string $k, array $id): array => $this->sqliteClaim($pdo, $k, $id),
            function (string $k, array $out) use ($pdo): void { $this->sqliteFinish($pdo, $k, $out); },
            static function (array $entry) use (&$reconciliations): void {
                $reconciliations[] = $entry;
            },
            static fn (): array => self::BASE_VERSIONS,
        );

        // 1. A commits with op-shared-1, amount=100.
        $envA = $this->registry->seal('tenant.i4.iso', QueueBoundaryFactory::envelopePayload(
            'op-shared-1', self::GEN_A, self::BASE_VERSIONS, ['tenant_ref' => self::ACCOUNT_A, 'amount' => 100],
        ));
        self::assertSame('committed:A:op-shared-1:100', $this->boundary->run($envA));
        self::assertSame(1, $writes['A']);

        // 2. B with the exact same operation_ref MUST be rejected (no leakage of A's result, no write).
        $active = $bindingB;
        $envB = $this->registry->seal('tenant.i4.iso', QueueBoundaryFactory::envelopePayload(
            'op-shared-1', self::GEN_B, self::BASE_VERSIONS, ['tenant_ref' => self::ACCOUNT_B, 'amount' => 100],
        ));
        try {
            $this->boundary->run($envB);
            self::fail('Tenant B must not receive Tenant A outcome for colliding key.');
        } catch (ContextDenied) {
        }
        self::assertSame(0, $writes['B']);
        self::assertSame('operation_identity_conflict', $reconciliations[0]['reason']);

        // 3. Modified command for A with same key MUST conflict (no silent stale receipt).
        $active = $bindingA;
        $envAModified = $this->registry->seal('tenant.i4.iso', QueueBoundaryFactory::envelopePayload(
            'op-shared-1', self::GEN_A, self::BASE_VERSIONS, ['tenant_ref' => self::ACCOUNT_A, 'amount' => 999],
        ));
        try {
            $this->boundary->run($envAModified);
            self::fail('Modified command with same key must conflict.');
        } catch (ContextDenied) {
        }
        self::assertSame(1, $writes['A']);
        self::assertSame('operation_identity_conflict', $reconciliations[1]['reason']);

        // 4. Conflicting operation_ref vs idempotency_key aliases MUST be rejected.
        $envAliasConflict = $this->registry->seal('tenant.i4.iso', array_merge(self::BASE_VERSIONS, [
            'operation_ref' => 'op-alias-1',
            'idempotency_key' => 'op-alias-2',
            'recovery_generation' => self::GEN_A,
            'tenant_ref' => self::ACCOUNT_A,
            'amount' => 50,
        ]));
        try {
            $this->boundary->run($envAliasConflict);
            self::fail('Conflicting key aliases must be rejected.');
        } catch (ContextDenied) {
        }
        self::assertSame(1, $writes['A']);
        self::assertSame('conflicting_operation_key_aliases', $reconciliations[2]['reason']);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    /** C10-04: All contested outcomes via real CellTenantRuntimeFactory record reconciliation exactly once. */
    public function testAllContestedOutcomesRecordReconciliationOnce(): void
    {
        $pdo = $this->openSqlite($this->sqlitePath);
        $bindingA = new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_A);
        $deployed = $bindingA;
        $runtime = CellTenantRuntimeFactory::buildRuntime(static function () use (&$deployed): ?CellTenantBinding {
            return $deployed;
        });

        $cases = [
            'stale_route' => static fn (): Selection => (new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_B))->toSelection(),
            'stale_incarnation' => static fn (): Selection => (new CellTenantBinding(self::ACCOUNT_A, 'inc-9', 'pg:A', self::GEN_A))->toSelection(),
            'access_revoked' => static fn (): Selection => (new CellTenantBinding(self::ACCOUNT_B, 'inc-1', 'pg:A', self::GEN_A))->toSelection(),
            'context_unavailable' => static fn (): Selection => $bindingA->toSelection(),
            'outcome_store_unavailable' => static fn (): Selection => $bindingA->toSelection(),
        ];

        $idx = 0;
        foreach ($cases as $expectedReason => $selector) {
            $idx++;
            $deployed = $expectedReason === 'context_unavailable' ? null : $bindingA;
            $writes = 0;
            $reconciliations = [];
            [$reg, $bound] = $this->freshBoundary();
            $factory = new QueueBoundaryFactory($reg, $runtime, static fn (): string => self::GEN_A);
            $factory->registerReevaluated(
                'tenant.i4.err',
                $selector,
                static function () use (&$writes): string {
                    $writes++;

                    return 'nope';
                },
                $expectedReason === 'outcome_store_unavailable'
                    ? static function (): array {
                        throw new RuntimeException('Outcome store offline');
                    }
                    : fn (string $k, array $id): array => $this->sqliteClaim($pdo, $k, $id),
                function (string $k, array $out) use ($pdo): void { $this->sqliteFinish($pdo, $k, $out); },
                static function (array $entry) use (&$reconciliations): void {
                    $reconciliations[] = $entry;
                },
                static fn (): array => self::BASE_VERSIONS,
            );
            $env = $reg->seal('tenant.i4.err', QueueBoundaryFactory::envelopePayload(
                "op-err-{$idx}", self::GEN_A, self::BASE_VERSIONS,
            ));
            try {
                $bound->run($env);
                self::fail("Expected failure for {$expectedReason}.");
            } catch (StaleRoute|StaleIncarnation|ContextDenied|ContextUnavailable|RuntimeException) {
            }
            self::assertSame(0, $writes, "Zero writes for {$expectedReason}");
            self::assertCount(1, $reconciliations, "Exactly one reconciliation for {$expectedReason}");
            self::assertSame($expectedReason, $reconciliations[0]['reason']);
            self::assertSame("op-err-{$idx}", $reconciliations[0]['operation_ref']);
            self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        }
    }

    /** C10-03 & C10-05: Real child-process crash/restart after SQLite commit + concurrent 2-worker race. */
    public function testRealRestartAfterCommitAndConcurrentRaceProduceExactlyOneEffect(): void
    {
        $workerScript = $this->writeWorkerScript();
        $this->registry->register('tenant.i4.proc', static fn (): null => null);
        $envA = $this->registry->seal('tenant.i4.proc', QueueBoundaryFactory::envelopePayload(
            'op-proc-A-1', self::GEN_A, self::BASE_VERSIONS, ['tenant_ref' => self::ACCOUNT_A, 'amount' => 42],
        ));
        $envB = $this->registry->seal('tenant.i4.proc', QueueBoundaryFactory::envelopePayload(
            'op-proc-B-1', self::GEN_B, self::BASE_VERSIONS, ['tenant_ref' => self::ACCOUNT_B, 'amount' => 7],
        ));

        // 1. Worker process 1 commits A to SQLite, then crashes (exit 137) BEFORE returning response.
        $crashRun = $this->spawnWorker($workerScript, 'commit_then_crash', $envA);
        self::assertSame(137, $crashRun['code'], 'Simulated crash after commit must exit 137: '.$crashRun['stderr']);

        // 2. Brand-new worker process 2 starts fresh and replays exact same envelope A.
        $replayRun = $this->spawnWorker($workerScript, 'normal', $envA);
        self::assertSame(0, $replayRun['code'], $replayRun['stderr']);
        $replayData = json_decode($replayRun['stdout'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('committed:A:op-proc-A-1:42', $replayData['result']);
        self::assertSame('Missing', $replayData['state_after']);
        self::assertSame([], $replayData['reconciliations']);

        // 3. Process executes B on fresh binding; zero leakage of A, exactly 1 write each.
        $runB = $this->spawnWorker($workerScript, 'normal', $envB);
        self::assertSame(0, $runB['code'], $runB['stderr']);
        $dataB = json_decode($runB['stdout'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('committed:B:op-proc-B-1:7', $dataB['result']);
        self::assertSame(self::ACCOUNT_B, $dataB['seen_tenant']);
        self::assertSame('Missing', $dataB['state_after']);

        $pdo = $this->openSqlite($this->sqlitePath);
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM effects WHERE op_key='op-proc-A-1'")->fetchColumn());
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM effects WHERE op_key='op-proc-B-1'")->fetchColumn());

        // 4. Concurrent 2-worker race on the EXACT same signed envelope A2.
        $envRace = $this->registry->seal('tenant.i4.proc', QueueBoundaryFactory::envelopePayload(
            'op-proc-race-1', self::GEN_A, self::BASE_VERSIONS, ['tenant_ref' => self::ACCOUNT_A, 'amount' => 99],
        ));
        $barrier = $this->directory.'/race.go';
        $p1 = $this->startWorkerProcess($workerScript, 'race', $envRace, $barrier);
        $p2 = $this->startWorkerProcess($workerScript, 'race', $envRace, $barrier);
        usleep(150_000);
        file_put_contents($barrier, 'go');
        $r1 = $this->finishWorkerProcess($p1);
        $r2 = $this->finishWorkerProcess($p2);

        $raceEffects = (int) $pdo->query("SELECT COUNT(*) FROM effects WHERE op_key='op-proc-race-1'")->fetchColumn();
        self::assertSame(1, $raceEffects, 'Concurrent two-worker race MUST produce exactly 1 effect.');
        $codes = [$r1['code'], $r2['code']];
        sort($codes);
        self::assertSame(0, $codes[0], 'At least one racing worker must commit cleanly.');
        self::assertContains($codes[1], [0, 2], 'Second racing worker must replay receipt (0) or defer to reconciliation (2).');
    }

    /** C10-06: Rollback adapter handles the EXACT SAME signed envelope without a second write. */
    public function testRollbackAdapterOnIdenticalEnvelopePreservesReceiptWithoutDuplicateWrite(): void
    {
        $pdo = $this->openSqlite($this->sqlitePath);
        $bindingA = new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_A);
        $runtime = CellTenantRuntimeFactory::buildRuntime(static fn (): CellTenantBinding => $bindingA);

        $writes = 0;
        $reconciliations = [];
        // Forward run via registerReevaluated().
        [$reg1, $bound1] = $this->freshBoundary();
        $fwdFactory = new QueueBoundaryFactory($reg1, $runtime, static fn (): string => self::GEN_A);
        $fwdFactory->registerReevaluated(
            'tenant.i4.rollback',
            static fn (): Selection => $bindingA->toSelection(),
            static function (array $p) use (&$writes, $pdo): string {
                $writes++;
                $pdo->prepare('INSERT INTO effects (tenant, op_key, amount) VALUES (?, ?, ?)')->execute(['A', $p['operation_ref'], $p['amount']]);

                return "committed:A:{$p['operation_ref']}:{$p['amount']}";
            },
            fn (string $k, array $id): array => $this->sqliteClaim($pdo, $k, $id),
            function (string $k, array $out) use ($pdo): void { $this->sqliteFinish($pdo, $k, $out); },
            static function (array $e) use (&$reconciliations): void {
                $reconciliations[] = $e;
            },
            static fn (): array => self::BASE_VERSIONS,
        );
        $env = $reg1->seal('tenant.i4.rollback', QueueBoundaryFactory::envelopePayload(
            'op-rb-1', self::GEN_A, self::BASE_VERSIONS, ['tenant_ref' => self::ACCOUNT_A, 'amount' => 11],
        ));
        self::assertSame('committed:A:op-rb-1:11', $bound1->run($env));
        self::assertSame(1, $writes);

        // Rollback run on a BRAND-NEW QueueBoundaryFactory instance with the IDENTICAL signed envelope.
        [$reg2, $bound2] = $this->freshBoundary();
        $rbFactory = new QueueBoundaryFactory($reg2, $runtime, static fn (): string => self::GEN_A);
        $rbFactory->registerCompatibleRollback(
            'tenant.i4.rollback',
            static fn (): Selection => $bindingA->toSelection(),
            static function () use (&$writes): string {
                $writes++;

                return 'duplicate-write-must-not-happen';
            },
            fn (string $k): ?array => $this->sqliteLookup($pdo, $k),
            static function (array $e) use (&$reconciliations): void {
                $reconciliations[] = $e;
            },
        );
        self::assertSame('committed:A:op-rb-1:11', $bound2->run($env));
        self::assertSame(1, $writes, 'Rollback on identical envelope MUST NOT execute a second write.');
        self::assertSame([], $reconciliations);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    /** @param array<string, bool|int|string|null> $payload @param array<string, int|string|null>|null $current */
    private function assertVersionCaseBlocked(string $label, array $payload, ?array $current, bool $withProvider, string $expectedReason): void
    {
        $pdo = $this->openSqlite($this->sqlitePath);
        $bindingA = new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_A);
        $runtime = CellTenantRuntimeFactory::buildRuntime(static fn (): CellTenantBinding => $bindingA);
        [$reg, $bound] = $this->freshBoundary();
        $writes = 0;
        $reconciliations = [];
        $factory = new QueueBoundaryFactory($reg, $runtime, static fn (): string => self::GEN_A);
        $factory->registerReevaluated(
            'tenant.i4.ver',
            static fn (): Selection => $bindingA->toSelection(),
            static function () use (&$writes): string {
                $writes++;

                return 'unexpected';
            },
            fn (string $k, array $id): array => $this->sqliteClaim($pdo, $k, $id),
            function (string $k, array $out) use ($pdo): void { $this->sqliteFinish($pdo, $k, $out); },
            static function (array $entry) use (&$reconciliations): void {
                $reconciliations[] = $entry;
            },
            $withProvider ? static fn (): array => $current ?? [] : null,
        );
        $env = $reg->seal('tenant.i4.ver', $payload);
        try {
            $bound->run($env);
            self::fail("Version case {$label} must be blocked.");
        } catch (ContextDenied|RecoveryGenerationFence) {
        }
        self::assertSame(0, $writes, "Zero writes for {$label}");
        self::assertCount(1, $reconciliations, "Single reconciliation for {$label}");
        self::assertSame($expectedReason, $reconciliations[0]['reason'], "Reason mismatch for {$label}");
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    /** @return array{0: QueueRegistry, 1: QueueContextBoundary} */
    private function freshBoundary(): array
    {
        $reg = new QueueRegistry(new FileSecrets($this->directory), $this->hygiene);

        return [$reg, new QueueContextBoundary($reg, $this->hygiene)];
    }

    private function initSqlite(string $path): void
    {
        $pdo = $this->openSqlite($path);
        $pdo->exec('CREATE TABLE IF NOT EXISTS outcomes (operation_key TEXT PRIMARY KEY, status TEXT NOT NULL, job_type TEXT NOT NULL, scope TEXT NOT NULL, command_fingerprint TEXT NOT NULL, result_json TEXT)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS effects (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant TEXT NOT NULL, op_key TEXT NOT NULL, amount INTEGER NOT NULL)');
    }

    private function openSqlite(string $path): PDO
    {
        $pdo = new PDO('sqlite:'.$path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 5000');

        return $pdo;
    }

    /** @param array{type: string, scope: string, command_fingerprint: string} $identity @return array{status: string, type?: string, scope?: string, command_fingerprint?: string, result?: mixed} */
    private function sqliteClaim(PDO $pdo, string $key, array $identity): array
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $pdo->prepare('SELECT status, job_type, scope, command_fingerprint, result_json FROM outcomes WHERE operation_key = ?');
            $stmt->execute([$key]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $pdo->exec('COMMIT');

                return [
                    'status' => (string) $row['status'],
                    'type' => (string) $row['job_type'],
                    'scope' => (string) $row['scope'],
                    'command_fingerprint' => (string) $row['command_fingerprint'],
                    'result' => is_string($row['result_json']) ? json_decode($row['result_json'], true, flags: JSON_THROW_ON_ERROR) : null,
                ];
            }
            $ins = $pdo->prepare('INSERT INTO outcomes (operation_key, status, job_type, scope, command_fingerprint, result_json) VALUES (?, ?, ?, ?, ?, NULL)');
            $ins->execute([$key, 'in_progress', $identity['type'], $identity['scope'], $identity['command_fingerprint']]);
            $pdo->exec('COMMIT');

            return ['status' => 'claimed'];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
    }

    /** @param array{status: string, type: string, scope: string, command_fingerprint: string, result?: mixed} $outcome */
    private function sqliteFinish(PDO $pdo, string $key, array $outcome): void
    {
        $json = array_key_exists('result', $outcome) ? json_encode($outcome['result'], JSON_THROW_ON_ERROR) : null;
        $stmt = $pdo->prepare('UPDATE outcomes SET status = ?, result_json = ? WHERE operation_key = ? AND job_type = ? AND scope = ? AND command_fingerprint = ?');
        $stmt->execute([$outcome['status'], $json, $key, $outcome['type'], $outcome['scope'], $outcome['command_fingerprint']]);
    }

    /** @return ?array{status: string, type?: string, scope?: string, command_fingerprint?: string, result?: mixed} */
    private function sqliteLookup(PDO $pdo, string $key): ?array
    {
        $stmt = $pdo->prepare('SELECT status, job_type, scope, command_fingerprint, result_json FROM outcomes WHERE operation_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'status' => (string) $row['status'],
            'type' => (string) $row['job_type'],
            'scope' => (string) $row['scope'],
            'command_fingerprint' => (string) $row['command_fingerprint'],
            'result' => is_string($row['result_json']) ? json_decode($row['result_json'], true, flags: JSON_THROW_ON_ERROR) : null,
        ];
    }

    private function writeWorkerScript(): string
    {
        $script = $this->directory.'/worker.php';
        $bootstrap = realpath(__DIR__.'/../../../testing/tests/unit-bootstrap.php');
        file_put_contents($script, <<<PHP
<?php
declare(strict_types=1);
require '{$bootstrap}';
use FlexChassis\\Runtime\\{ConnectionHygiene, FileSecrets, QueueContextBoundary, QueueRegistry};
use FlexChassis\\Runtime\\Tenancy\\{CellTenantBinding, CellTenantRuntimeFactory, QueueBoundaryFactory};
use Illuminate\\Database\\DatabaseManager;
use Tenant\\Data\\Context\\Selection;

[\$_, \$dir, \$sqlitePath, \$mode, \$envelope, \$barrier] = array_pad(\$argv, 6, '');
if (\$mode === 'race' && \$barrier !== '') {
    while (!is_file(\$barrier)) { usleep(5000); }
}

\$pdo = new PDO('sqlite:'.\$sqlitePath);
\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
\$pdo->exec('PRAGMA busy_timeout = 5000');

\$outer = json_decode(\$envelope, true, 8, JSON_THROW_ON_ERROR);
\$msg = json_decode(\$outer['message'], true, 8, JSON_THROW_ON_ERROR);
\$tenantRef = (string) \$msg['payload']['tenant_ref'];
\$gen = (string) \$msg['payload']['recovery_generation'];
\$binding = new CellTenantBinding(\$tenantRef, 'inc-1', \$tenantRef === '0194f3a0-0001-7000-8000-00000000000a' ? 'pg:A' : 'pg:B', \$gen);
\$runtime = CellTenantRuntimeFactory::buildRuntime(static fn (): CellTenantBinding => \$binding);
\$db = (new ReflectionClass(DatabaseManager::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(DatabaseManager::class, 'connections'))->setValue(\$db, []);
\$hygiene = new ConnectionHygiene(\$db);
\$registry = new QueueRegistry(new FileSecrets(\$dir), \$hygiene);
\$boundary = new QueueContextBoundary(\$registry, \$hygiene);
\$reconciliations = [];
\$seenTenant = null;
\$factory = new QueueBoundaryFactory(\$registry, \$runtime, static fn (): string => \$gen);
\$factory->registerReevaluated(
    'tenant.i4.proc',
    static fn (): Selection => \$binding->toSelection(),
    static function (array \$p) use (\$pdo, \$runtime, &\$seenTenant): string {
        \$seenTenant = \$runtime->current()->context?->identity->id;
        \$label = \$seenTenant === '0194f3a0-0001-7000-8000-00000000000a' ? 'A' : 'B';
        \$pdo->prepare('INSERT INTO effects (tenant, op_key, amount) VALUES (?, ?, ?)')->execute([\$label, \$p['operation_ref'], \$p['amount']]);
        return "committed:{\$label}:{\$p['operation_ref']}:{\$p['amount']}";
    },
    static function (string \$k, array \$id) use (\$pdo): array {
        \$pdo->exec('BEGIN IMMEDIATE');
        try {
            \$s = \$pdo->prepare('SELECT status, job_type, scope, command_fingerprint, result_json FROM outcomes WHERE operation_key = ?');
            \$s->execute([\$k]);
            \$r = \$s->fetch(PDO::FETCH_ASSOC);
            if (is_array(\$r)) {
                \$pdo->exec('COMMIT');
                return [
                    'status' => (string) \$r['status'],
                    'type' => (string) \$r['job_type'],
                    'scope' => (string) \$r['scope'],
                    'command_fingerprint' => (string) \$r['command_fingerprint'],
                    'result' => is_string(\$r['result_json']) ? json_decode(\$r['result_json'], true, flags: JSON_THROW_ON_ERROR) : null,
                ];
            }
            \$pdo->prepare('INSERT INTO outcomes (operation_key, status, job_type, scope, command_fingerprint, result_json) VALUES (?, ?, ?, ?, ?, NULL)')
                ->execute([\$k, 'in_progress', \$id['type'], \$id['scope'], \$id['command_fingerprint']]);
            \$pdo->exec('COMMIT');
            return ['status' => 'claimed'];
        } catch (Throwable \$e) {
            if (\$pdo->inTransaction()) { \$pdo->exec('ROLLBACK'); }
            throw \$e;
        }
    },
    static function (string \$k, array \$out) use (\$pdo, \$mode): void {
        \$json = array_key_exists('result', \$out) ? json_encode(\$out['result'], JSON_THROW_ON_ERROR) : null;
        \$pdo->prepare('UPDATE outcomes SET status = ?, result_json = ? WHERE operation_key = ?')->execute([\$out['status'], \$json, \$k]);
        if (\$mode === 'commit_then_crash' && \$out['status'] === 'committed') {
            exit(137);
        }
    },
    static function (array \$e) use (&\$reconciliations): void { \$reconciliations[] = \$e; },
    static fn (): array => ['binding_version' => 12, 'placement_epoch' => 4, 'policy_epoch' => 6, 'staff_epoch' => 9],
);
try {
    \$res = \$boundary->run(\$envelope);
    echo json_encode([
        'result' => \$res,
        'seen_tenant' => \$seenTenant,
        'state_after' => \$runtime->current()->kind->name,
        'reconciliations' => \$reconciliations,
    ], JSON_THROW_ON_ERROR);
    exit(0);
} catch (Throwable \$e) {
    fwrite(STDERR, \$e::class.': '.\$e->getMessage()."\\n");
    exit(2);
}
PHP);

        return $script;
    }

    /** @return array{code: int, stdout: string, stderr: string} */
    private function spawnWorker(string $script, string $mode, string $envelope): array
    {
        return $this->finishWorkerProcess($this->startWorkerProcess($script, $mode, $envelope));
    }

    /** @return array{proc: resource, pipes: array<int, resource>} */
    private function startWorkerProcess(string $script, string $mode, string $envelope, string $barrier = ''): array
    {
        $cmd = [PHP_BINARY, $script, $this->directory, $this->sqlitePath, $mode, $envelope, $barrier];
        $pipes = [];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('Failed to spawn worker process.');
        }
        fclose($pipes[0]);

        return ['proc' => $proc, 'pipes' => $pipes];
    }

    /** @param array{proc: resource, pipes: array<int, resource>} $handle @return array{code: int, stdout: string, stderr: string} */
    private function finishWorkerProcess(array $handle): array
    {
        $stdout = (string) stream_get_contents($handle['pipes'][1]);
        $stderr = (string) stream_get_contents($handle['pipes'][2]);
        fclose($handle['pipes'][1]);
        fclose($handle['pipes'][2]);
        $code = proc_close($handle['proc']);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
